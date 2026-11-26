<?php

namespace Tests\Feature;

use App\Http\Controllers\WalkController;
use App\Services\NearbyWalkPhotos;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WalkQuestTest extends TestCase
{
    private const ORIGIN = ['latitude' => 35.6588, 'longitude' => 139.6998];

    public function test_catalog_is_playable_in_both_eras_and_answers_stay_hidden(): void
    {
        foreach (['modern', 'showa'] as $era) {
            $start = $this->postJson('/walk/start', ['demo' => true, 'era' => $era, 'minutes' => 30])->assertOk();
            $base = '/walk/'.$start->json('round');
            $spot = collect(config('walk_spots'))->firstWhere('id', session('walk.id'));
            $this->assertSame($era, $spot['era']);
            $start->assertJsonPath('photoYear', $spot['takenYear'])
                ->assertJsonMissingPath('spot')->assertDontSee($spot['name']);
            $this->get($base.'/photo')->assertOk();
            $this->postJson($base.'/distance', $spot)->assertOk()->assertJsonMissingPath('distance');
            $this->postJson($base.'/answer', array_merge($spot, ['pin' => ['latitude' => 0, 'longitude' => 0]]))->assertUnprocessable();
            $this->postJson($base.'/answer', array_merge($spot, ['pin' => $spot]))->assertOk()
                ->assertJsonPath('score', 100)->assertJsonPath('spot.name', $spot['name']);
        }
    }

    public function test_live_walk_requires_a_nearby_candidate_and_a_recent_accurate_fix(): void
    {
        Http::preventStrayRequests();
        Http::fake(['commons.wikimedia.org/*' => Http::response(['query' => ['geosearch' => []]])]);

        $settings = ['demo' => false, 'era' => 'modern', 'minutes' => 30];
        $this->postJson('/walk/start', $settings + ['latitude' => 0, 'longitude' => 0])->assertUnprocessable();
        $start = $this->postJson('/walk/start', $settings + self::ORIGIN)->assertOk();
        Http::assertSentCount(2);
        $url = '/walk/'.$start->json('round').'/answer';
        $hintUrl = '/walk/'.$start->json('round').'/hint';
        $this->postJson($hintUrl, self::ORIGIN + ['kind' => 'distance', 'accuracy' => 5, 'timestamp' => 0])
            ->assertUnprocessable();
        $this->postJson($hintUrl, self::ORIGIN + ['kind' => 'distance', 'accuracy' => 5, 'timestamp' => microtime(true) * 1000])
            ->assertOk()->assertJsonPath('distanceHintsRemaining', 1);
        $input = self::ORIGIN + ['pin' => self::ORIGIN];
        $this->postJson($url, $input + ['accuracy' => 5, 'timestamp' => 0])->assertUnprocessable();
        $this->postJson($url, $input + ['accuracy' => 90, 'timestamp' => microtime(true) * 1000])->assertUnprocessable();
        $this->postJson($url, $input + ['accuracy' => 5, 'timestamp' => microtime(true) * 1000])->assertOk();
    }

    public function test_live_walk_can_use_a_licensed_photo_outside_shibuya(): void
    {
        $origin = ['latitude' => 34.702485, 'longitude' => 135.495951];
        $destination = ['latitude' => 34.7034, 'longitude' => 135.4969];
        $recent = ['id' => 'commons-103', 'latitude' => 34.701, 'longitude' => 135.495951];
        $thumbnail = 'https://thumb.wikimedia.org/wikipedia/commons/thumb/a/a1/Destination.jpg/500px-Destination.jpg';
        $license = 'https://creativecommons.org/licenses/by-sa/4.0/';
        $image = [
            'mime' => 'image/jpeg',
            'thumburl' => $thumbnail.'?utm_source=commons.wikimedia.org',
            'extmetadata' => [
                'Artist' => ['value' => '<b>Photographer</b>'],
                'DateTimeOriginal' => ['value' => 'Taken on 1 May 2024'],
                'LicenseShortName' => ['value' => 'CC BY-SA 4.0'],
                'LicenseUrl' => ['value' => $license],
            ],
        ];

        Http::preventStrayRequests();
        Http::fake([
            'commons.wikimedia.org/*' => Http::sequence()
                ->push(['query' => ['geosearch' => [
                    ['pageid' => 103, 'title' => 'File:Recently visited.jpg', 'lat' => $recent['latitude'], 'lon' => $recent['longitude']],
                    ['pageid' => 101, 'title' => 'File:Osaka destination.jpg', 'lat' => $destination['latitude'], 'lon' => $destination['longitude']],
                    ['pageid' => 102, 'title' => 'File:Out of walking range.jpg', 'lat' => 34.707, 'lon' => 135.495951],
                ]]])
                ->push(['query' => ['pages' => [
                    ['pageid' => 103, 'imageinfo' => [$image]],
                    ['pageid' => 101, 'imageinfo' => [$image]],
                ]]]),
            $thumbnail => Http::response(file_get_contents(storage_path('app/walk-photos/photo-2.jpg'))),
        ]);

        $this->withSession(['recentWalkSpots' => [$recent]]);
        $start = $this->postJson('/walk/start', $origin + ['demo' => false, 'era' => 'modern', 'minutes' => 15])
            ->assertOk()->assertJsonPath('photoLicenseUrl', $license)
            ->assertJsonPath('photoYear', 2024)
            ->assertJsonMissingPath('spot')->assertDontSee('Osaka destination')->assertDontSee('thumb.wikimedia.org');
        $base = '/walk/'.$start->json('round');

        $this->get($base.'/photo')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->postJson($base.'/distance', $destination)->assertOk()->assertExactJson(['trend' => 'closer']);
        $this->postJson($base.'/answer', $destination + [
            'pin' => $destination, 'accuracy' => 5, 'timestamp' => microtime(true) * 1000,
        ])->assertOk()->assertJsonPath('score', 100)->assertJsonPath('spot.name', 'Osaka destination')
            ->assertJsonPath('spot.source', 'https://commons.wikimedia.org/?curid=101');

        Http::assertSent(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return ($query['gscoord'] ?? null) === '34.70|135.50';
        });
        Http::assertSent(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return ($query['pageids'] ?? null) === '101|103';
        });
    }

    public function test_modern_photos_prefer_recent_years_within_the_same_location_priority(): void
    {
        $olderYear = now()->year - 10;
        $recentYear = now()->year - 1;
        $location = fn (int $pageId, int $priority) => self::ORIGIN + [
            'id' => 'commons-'.$pageId,
            'pageId' => $pageId,
            'title' => 'File:Example '.$pageId.'.jpg',
            'selectionPriority' => $priority,
        ];
        $page = fn (int $pageId, int $year) => [
            'pageid' => $pageId,
            'imageinfo' => [[
                'mime' => 'image/jpeg',
                'thumburl' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/a/a1/Example.jpg/500px-Example.jpg',
                'extmetadata' => [
                    'Artist' => ['value' => 'Photographer'],
                    'DateTimeOriginal' => ['value' => $year.'-04-12'],
                    'LicenseShortName' => ['value' => 'CC BY-SA 4.0'],
                    'LicenseUrl' => ['value' => 'https://creativecommons.org/licenses/by-sa/4.0/'],
                ],
            ]],
        ];
        Http::preventStrayRequests();
        Http::fake(['commons.wikimedia.org/*' => Http::sequence()
            ->push(['query' => ['pages' => [$page(101, $olderYear), $page(102, $recentYear)]]])
            ->push(['query' => ['pages' => [$page(101, $olderYear), $page(103, $recentYear)]]]),
        ]);

        $photos = app(NearbyWalkPhotos::class);
        $fresh = $photos->choose([$location(101, 0), $location(102, 0)], 'modern');
        $fallback = $photos->choose([$location(101, 0), $location(103, 2)], 'modern');

        $this->assertSame('commons-102', $fresh['id']);
        $this->assertSame($recentYear, $fresh['takenYear']);
        $this->assertSame('commons-101', $fallback['id']);
        $this->assertSame($olderYear, $fallback['takenYear']);
    }

    public function test_short_walk_prefers_a_different_area_and_keeps_sparse_areas_playable(): void
    {
        $template = config('walk_spots')[1];
        $spot = fn (string $id, float $offset) => array_replace($template, [
            'id' => $id,
            'latitude' => self::ORIGIN['latitude'],
            'longitude' => self::ORIGIN['longitude'] + $offset,
        ]);
        $recent = $spot('recent', 0.001);
        $neighbor = $spot('neighbor', 0.0013);
        $differentArea = $spot('different-area', -0.003);
        $outside = $spot('outside', 0.006);
        config(['walk_spots' => [$recent, $neighbor, $differentArea, $outside]]);
        $this->withSession(['recentWalkSpots' => [$recent]]);
        $demo = ['demo' => true, 'era' => 'modern'];

        $this->postJson('/walk/start', $demo + ['minutes' => 15])->assertOk()
            ->assertSessionHas('walk.id', $differentArea['id']);
        $this->postJson('/walk/start', $demo + ['minutes' => 15])->assertOk()
            ->assertSessionHas('walk.id', $neighbor['id']);

        config(['walk_spots' => [$neighbor]]);
        $this->postJson('/walk/start', $demo + ['minutes' => 15])->assertOk()
            ->assertSessionHas('walk.id', $neighbor['id']);

        config(['walk_spots' => [$outside]]);
        $this->postJson('/walk/start', $demo + ['minutes' => 15])->assertUnprocessable()
            ->assertJsonPath('retryMinutes', 30);
        $this->postJson('/walk/start', $demo + ['minutes' => 30])->assertOk()
            ->assertSessionHas('walk.id', $outside['id']);
    }

    public function test_guidance_uses_the_current_location_and_limits_distance_hints_per_round(): void
    {
        $origin = self::ORIGIN;
        $target = array_replace(config('walk_spots')[1], [
            'latitude' => $origin['latitude'],
            'longitude' => $origin['longitude'] + 0.002,
        ]);
        config(['walk_spots' => [$target]]);
        $settings = ['demo' => true, 'era' => 'modern', 'minutes' => 30];
        $start = $this->postJson('/walk/start', $settings)
            ->assertOk()->assertJsonPath('distanceHintsRemaining', 2)->assertJsonMissingPath('distance');
        $base = '/walk/'.$start->json('round');

        $closer = array_replace($origin, ['longitude' => $origin['longitude'] + 0.001]);
        $this->postJson($base.'/distance', $origin)->assertOk()->assertExactJson(['trend' => 'steady']);
        $this->postJson($base.'/distance', $closer)->assertOk()->assertExactJson(['trend' => 'closer']);
        $this->postJson($base.'/distance', $origin)->assertOk()->assertExactJson(['trend' => 'farther']);

        $this->postJson($base.'/hint', $origin + ['kind' => 'direction'])
            ->assertOk()->assertExactJson([
                'message' => '現在地から見て、目的地は東の方角です。',
                'distanceHintsRemaining' => 2,
            ]);
        $this->postJson($base.'/hint', $origin + ['kind' => 'distance'])
            ->assertOk()->assertExactJson([
                'message' => '目的地まで直線で約200 mです。',
                'distanceHintsRemaining' => 1,
            ]);
        $this->postJson($base.'/hint', $closer + ['kind' => 'distance'])
            ->assertOk()->assertExactJson([
                'message' => '目的地まで直線で約100 mです。',
                'distanceHintsRemaining' => 0,
            ]);
        $this->postJson($base.'/hint', $origin + ['kind' => 'distance'])
            ->assertOk()->assertExactJson([
                'message' => '距離のヒントは使い切りました。',
                'distanceHintsRemaining' => 0,
            ]);
        $this->postJson($base.'/hint', $origin + ['kind' => 'direction'])
            ->assertOk()->assertJsonPath('distanceHintsRemaining', 0);
        $this->postJson('/walk/start', $settings)->assertOk()->assertJsonPath('distanceHintsRemaining', 2);
    }

    public function test_score_boundaries(): void
    {
        foreach ([[0,100],[10,100],[10.01,90],[30,90],[30.01,70],[50,70],[50.01,40],[100,40],[100.01,0]] as [$distance,$score]) {
            $this->assertSame($score, WalkController::score($distance));
        }
    }
}
