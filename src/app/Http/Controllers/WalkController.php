<?php

namespace App\Http\Controllers;

use App\Services\NearbyWalkPhotos;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use UnexpectedValueException;

class WalkController extends Controller
{
    private const DEMO_START = ['latitude' => 35.6588, 'longitude' => 139.6998];

    private const DISTANCE_HINT_LIMIT = 2;

    private const RECENT_SPOT_LIMIT = 4;

    private const NEAR_RECENT_SPOT_METERS = 100;

    public function __construct(private NearbyWalkPhotos $nearbyPhotos)
    {
    }

    public function start(Request $request)
    {
        $settings = $request->validate([
            'minutes' => ['required', Rule::in(config('walk.minutes'))],
            'era' => ['required', Rule::in(['showa', 'modern'])],
            'demo' => ['required', 'boolean'],
        ]);
        $origin = $settings['demo'] ? self::DEMO_START : $this->location($request);
        // 70 m/min on foot, allowing 30% extra distance for the street network.
        $radius = $settings['minutes'] / 2 * 70 / 1.3;
        $session = $request->session();
        $recent = $session->get('recentWalkSpots', []);
        $spots = collect(config('walk_spots'))->where('era', $settings['era'])
            ->filter(function (array $spot) use ($origin, $radius, $settings) {
                $meters = self::meters($origin, $spot);

                return $meters <= $radius && ($settings['demo'] || $meters >= 50);
            });
        $spot = null;
        if (!$settings['demo'] && ($settings['era'] === 'modern' || $spots->isEmpty())) {
            try {
                $locations = collect($this->nearbyPhotos->locations($origin, $radius))
                    ->filter(function (array $location) use ($origin, $radius) {
                        $meters = self::meters($origin, $location);

                        return $meters >= 50 && $meters <= $radius;
                    });
                $candidates = $this->orderCandidates($locations->all(), $origin, $radius, $recent);
                $spot = $this->nearbyPhotos->choose($candidates, $settings['era']);
            } catch (ConnectionException|RequestException|UnexpectedValueException) {
                if ($spots->isEmpty()) {
                    return response()->json(['message' => '周辺の写真を取得できませんでした。時間をおいて再試行するか、渋谷デモでお試しください。'], 503);
                }
            }
        }

        $spot ??= $this->orderCandidates($spots->all(), $origin, $radius, $recent)[0] ?? null;
        if (!$spot) {
            return response()->json([
                'message' => '歩ける範囲に出題できる写真が見つかりませんでした。時間か時代を変えるか、渋谷デモでお試しください。',
                'retryMinutes' => (int) $settings['minutes'] === 15 ? 30 : null,
            ], 422);
        }

        $recent = array_filter($recent, fn (array $previous) => $previous['id'] !== $spot['id']);
        array_unshift($recent, [
            'id' => $spot['id'],
            'latitude' => $spot['latitude'],
            'longitude' => $spot['longitude'],
        ]);
        $session->put('recentWalkSpots', array_slice($recent, 0, self::RECENT_SPOT_LIMIT));

        $comparison = $this->comparison($spot);
        $round = (string) Str::uuid();
        $walk = [
            'round' => $round,
            'id' => $spot['id'],
            'demo' => (bool) $settings['demo'],
            'trendDistance' => self::meters($origin, $spot),
        ];
        if (isset($spot['photoUrl'])) {
            $walk['spot'] = $spot;
        }
        $session->put('walk', $walk);

        return response()->json([
            'comparisonCredit' => $comparison['credit'] ?? null,
            'credit' => $spot['credit'], 'round' => $round, 'origin' => array_intersect_key($origin, self::DEMO_START),
            'photoLicenseUrl' => isset($spot['photoUrl']) ? $spot['licenseUrl'] : null,
            'photoYear' => $spot['takenYear'] ?? null,
            'distanceHintsRemaining' => self::DISTANCE_HINT_LIMIT, 'hints' => $spot['hints'],
        ]);
    }

    private function orderCandidates(array $candidates, array $origin, float $radius, array $recent): array
    {
        $tiers = [];
        foreach ($candidates as $candidate) {
            $priority = 0;
            foreach ($recent as $previous) {
                if ($candidate['id'] === $previous['id']) {
                    $priority = 2;
                    break;
                }
                if (self::meters($candidate, $previous) < self::NEAR_RECENT_SPOT_METERS) {
                    $priority = 1;
                }
            }

            $band = min(2, (int) floor(3 * self::meters($origin, $candidate) / $radius));
            $sector = self::directionIndex($origin, $candidate);
            $tiers[$priority][$sector.':'.$band][] = $candidate + ['selectionPriority' => $priority];
        }

        ksort($tiers);
        $ordered = [];
        foreach ($tiers as $buckets) {
            $buckets = array_values($buckets);
            shuffle($buckets);
            foreach (array_keys($buckets) as $index) {
                shuffle($buckets[$index]);
            }

            // Give each direction and distance band a turn before drawing from it again.
            $largestBucket = max(array_map('count', $buckets));
            for ($index = 0; $index < $largestBucket; $index++) {
                foreach ($buckets as $bucket) {
                    if (isset($bucket[$index])) {
                        $ordered[] = $bucket[$index];
                    }
                }
            }
        }

        return $ordered;
    }

    private function spot(Request $request, string $round): array
    {
        abort_unless($request->session()->get('walk.round') === $round, 409, '探索が切り替わりました。最初から始めてください。');
        return $request->session()->get('walk.spot')
            ?? collect(config('walk_spots'))->firstWhere('id', $request->session()->get('walk.id'));
    }

    private function location(Request $request): array
    {
        return $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);
    }

    private function recentLocation(Request $request): array
    {
        $location = $this->location($request);
        if ($request->session()->get('walk.demo')) {
            return $location;
        }

        $fix = $request->validate(['accuracy' => 'required|numeric|min:0', 'timestamp' => 'required|numeric']);
        abort_if(
            $fix['accuracy'] > 80 || abs(microtime(true) - $fix['timestamp'] / 1000) > 60,
            422,
            'GPSの精度が足りません。空の開けた場所で再取得してください。'
        );

        return $location + ['accuracy' => $fix['accuracy']];
    }

    private function comparison(array $spot): ?array
    {
        return isset($spot['comparisonId'])
            ? collect(config('walk_spots'))->firstWhere('id', $spot['comparisonId'])
            : null;
    }

    public function photo(Request $request, string $round)
    {
        $spot = $this->spot($request, $round);
        if ($request->boolean('comparison')) {
            $spot = $this->comparison($spot);
            abort_unless($spot, 404);
        }
        if (isset($spot['photoUrl'])) {
            $photo = $this->nearbyPhotos->photo($spot['photoUrl']);
            abort_if($photo === null, 503);

            return response($photo, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store']);
        }

        return response()->file(storage_path('app/walk-photos/'.$spot['image']), ['Cache-Control' => 'private, no-store']);
    }

    public function distance(Request $request, string $round)
    {
        $spot = $this->spot($request, $round);
        $location = $this->location($request);
        $accuracy = $request->validate(['accuracy' => 'sometimes|numeric|min:0'])['accuracy'] ?? 0;
        if ($accuracy > 80) {
            return response()->json(['trend' => 'uncertain']);
        }

        $session = $request->session();
        $distance = self::meters($location, $spot);
        $baseline = $session->get('walk.trendDistance');
        if ($baseline === null) {
            $session->put('walk.trendDistance', $distance);

            return response()->json(['trend' => 'steady']);
        }
        if (abs($distance - $baseline) < max(25, $accuracy)) {
            return response()->json(['trend' => 'steady']);
        }

        // Keep the baseline until the change exceeds normal GPS drift.
        $session->put('walk.trendDistance', $distance);

        return response()->json(['trend' => $distance < $baseline ? 'closer' : 'farther']);
    }

    public function hint(Request $request, string $round)
    {
        $spot = $this->spot($request, $round);
        $session = $request->session();
        abort_if($session->has('walk.result'), 409, 'この探索は終了しました。');
        $kind = $request->validate(['kind' => ['required', Rule::in(['direction', 'distance'])]])['kind'];
        $remaining = $session->get('walk.distanceHintsRemaining', self::DISTANCE_HINT_LIMIT);
        $location = $this->recentLocation($request);
        $meters = self::meters($location, $spot);

        if ($kind === 'direction') {
            $message = $meters < max(30, $location['accuracy'] ?? 0)
                ? '目的地はすぐ近くです。写真と同じ景色を探してみましょう。'
                : '現在地から見て、目的地は'.self::direction($location, $spot).'の方角です。';
        } elseif ($remaining > 0) {
            $session->put('walk.distanceHintsRemaining', --$remaining);
            $increment = $meters < 300 ? 50 : 100;
            $message = $meters < 50
                ? '目的地まで直線でおよそ50 m以内です。'
                : '目的地まで直線で約'.(int) (round($meters / $increment) * $increment).' mです。';
        } else {
            $message = '距離のヒントは使い切りました。';
        }

        return response()->json(['message' => $message, 'distanceHintsRemaining' => $remaining]);
    }

    private static function direction(array $from, array $to): string
    {
        $directions = ['北', '北東', '東', '南東', '南', '南西', '西', '北西'];

        return $directions[self::directionIndex($from, $to)];
    }

    private static function directionIndex(array $from, array $to): int
    {
        $fromLat = deg2rad($from['latitude']);
        $toLat = deg2rad($to['latitude']);
        $longitude = deg2rad($to['longitude'] - $from['longitude']);
        $bearing = rad2deg(atan2(
            sin($longitude) * cos($toLat),
            cos($fromLat) * sin($toLat) - sin($fromLat) * cos($toLat) * cos($longitude)
        ));

        return (int) round(($bearing + 360) / 45) % 8;
    }

    public function answer(Request $request, string $round)
    {
        $spot = $this->spot($request, $round);
        if ($result = $request->session()->get('walk.result')) {
            return response()->json($result);
        }
        $location = $this->recentLocation($request);
        $pin = $request->validate([
            'pin.latitude' => 'required|numeric|between:-90,90',
            'pin.longitude' => 'required|numeric|between:-180,180',
        ])['pin'];
        if (self::meters($location, $pin) > 60) {
            return response()->json(['message' => '回答ピンから60 m以内に近づいてください。'], 422);
        }
        $error = self::meters($pin, $spot);
        $result = [
            'spot' => array_intersect_key($spot, array_flip(['name', 'latitude', 'longitude', 'credit', 'licenseUrl', 'source', 'description'])),
            'comparisonSource' => $this->comparison($spot)['source'] ?? null,
            'pin' => $pin, 'error' => round($error, 1), 'score' => self::score($error),
        ];
        $request->session()->put('walk.result', $result);
        return response()->json($result);
    }

    public static function meters(array $a, array $b): float
    {
        $dLat = deg2rad($b['latitude'] - $a['latitude']);
        $dLon = deg2rad($b['longitude'] - $a['longitude']);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a['latitude'])) * cos(deg2rad($b['latitude'])) * sin($dLon / 2) ** 2;
        return 12742000 * asin(sqrt(min(1, $h)));
    }

    public static function score(float $meters): int
    {
        return match (true) {
            $meters <= 10 => 100, $meters <= 30 => 90, $meters <= 50 => 70,
            $meters <= 100 => 40, default => 0,
        };
    }
}
