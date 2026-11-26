<?php

namespace App\Services;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use UnexpectedValueException;

final class NearbyWalkPhotos
{
    private const API = 'https://commons.wikimedia.org/w/api.php';

    private const MAX_PHOTO_BYTES = 2 * 1024 * 1024;

    private const RECENT_PHOTO_YEARS = 5;

    public function locations(array $origin, float $radius): array
    {
        // Search a coarse cell; the controller checks walking distance from the actual fix.
        $center = sprintf('%.2F|%.2F', $origin['latitude'], $origin['longitude']);
        $searchRadius = (int) ceil($radius) + 800;
        $limit = 300;
        $key = 'walk.commons.locations.'.sha1($center.'|'.$searchRadius.'|'.$limit);

        return Cache::remember($key, now()->addMinutes(30), function () use ($center, $searchRadius, $limit) {
            $result = $this->query([
                'list' => 'geosearch',
                'gscoord' => $center,
                'gsradius' => $searchRadius,
                'gsnamespace' => 6,
                'gsprimary' => 'primary',
                'gslimit' => $limit,
            ]);

            $locations = [];
            foreach ($result['geosearch'] ?? [] as $page) {
                $title = $page['title'] ?? '';
                if (!preg_match('/^File:.+\.jpe?g$/iu', $title)
                    || preg_match('/\b(?:aerial|satellite|diagram|ISS\d+)\b|空撮|航空写真|衛星写真/iu', $title)
                    || !isset($page['pageid'], $page['lat'], $page['lon'])) {
                    continue;
                }

                $locations[$page['pageid']] = [
                    'id' => 'commons-'.$page['pageid'],
                    'pageId' => $page['pageid'],
                    'title' => $title,
                    'latitude' => $page['lat'],
                    'longitude' => $page['lon'],
                ];
            }

            return array_values($locations);
        });
    }

    public function choose(array $locations, string $era): ?array
    {
        $fallback = null;
        $fallbackPriority = null;
        $recentFrom = now()->year - self::RECENT_PHOTO_YEARS + 1;

        // Extended metadata is expensive on Commons. Inspect a few files per query.
        foreach (array_slice(array_chunk($locations, 8), 0, 3) as $batch) {
            try {
                $result = $this->query([
                    'pageids' => implode('|', array_column($batch, 'pageId')),
                    'prop' => 'imageinfo',
                    'iiprop' => 'url|mime|extmetadata',
                    'iiurlwidth' => 500,
                    'iiextmetadatafilter' => 'Artist|DateTimeOriginal|LicenseShortName|LicenseUrl|Restrictions',
                ]);
            } catch (ConnectionException|RequestException|UnexpectedValueException $exception) {
                if ($fallback !== null) {
                    return $fallback;
                }
                throw $exception;
            }

            $images = array_column($result['pages'] ?? [], 'imageinfo', 'pageid');
            foreach ($batch as $location) {
                $priority = $location['selectionPriority'] ?? 0;
                if ($fallback !== null && $priority > $fallbackPriority) {
                    return $fallback;
                }

                $spot = $this->spot($location, $images[$location['pageId']][0] ?? [], $era);
                if ($spot === null) {
                    continue;
                }
                if ($era !== 'modern' || $spot['takenYear'] >= $recentFrom) {
                    return $spot;
                }
                if ($fallback === null || $spot['takenYear'] > $fallback['takenYear']) {
                    $fallback = $spot;
                    $fallbackPriority = $priority;
                }
            }
        }

        return $fallback;
    }

    public function photo(string $url): ?string
    {
        $url = $this->thumbnailUrl($url);
        if ($url === null) {
            return null;
        }

        return Cache::remember('walk.commons.photo.'.sha1($url), now()->addHours(6), function () use ($url) {
            try {
                $response = $this->client()->withOptions([
                    'stream' => true,
                    'read_timeout' => 3,
                ])->get($url);
                $body = $response->toPsrResponse()->getBody();

                try {
                    $bytes = $response->ok() ? Utils::copyToString($body, self::MAX_PHOTO_BYTES + 1) : '';
                } finally {
                    $body->close();
                }
            } catch (ConnectionException|RuntimeException) {
                return null;
            }

            // Re-encode the thumbnail to remove metadata such as camera GPS coordinates.
            if ($bytes === '' || strlen($bytes) > self::MAX_PHOTO_BYTES) {
                return null;
            }
            $size = @getimagesizefromstring($bytes);
            if (!$size || $size[2] !== IMAGETYPE_JPEG
                || $size[0] * $size[1] > 2_000_000 || !($image = @imagecreatefromstring($bytes))) {
                return null;
            }

            ob_start();
            try {
                return imagejpeg($image, null, 88) ? ob_get_contents() : null;
            } finally {
                ob_end_clean();
            }
        });
    }

    private function spot(array $location, array $image, string $era): ?array
    {
        $meta = $image['extmetadata'] ?? [];
        $photoUrl = $this->thumbnailUrl($image['thumburl'] ?? null);
        $artist = $this->metadata($meta, 'Artist');
        $license = $this->metadata($meta, 'LicenseShortName');
        $licenseUrl = $this->metadata($meta, 'LicenseUrl');
        $year = $this->yearForEra($this->metadata($meta, 'DateTimeOriginal'), $era);

        if (($image['mime'] ?? null) !== 'image/jpeg' || !$photoUrl || !$artist
            || $this->metadata($meta, 'Restrictions') !== ''
            || $year === null) {
            return null;
        }

        if ($license === 'Public domain') {
            $licenseUrl = null;
        } elseif (!preg_match('~^https://creativecommons\.org/(?:licenses/(?:by|by-sa)/[1-4]\.[05](?:/[a-z-]+)?|publicdomain/zero/1\.0)/?$~D', $licenseUrl)) {
            return null;
        }

        $name = str_replace('_', ' ', preg_replace('/\.jpe?g$/iu', '', substr($location['title'], 5)));

        return [
            'id' => $location['id'],
            'name' => $name,
            'latitude' => $location['latitude'],
            'longitude' => $location['longitude'],
            'era' => $era,
            'takenYear' => $year,
            'photoUrl' => $photoUrl,
            'credit' => "{$artist} · {$license} · Wikimedia Commons（表示用に再エンコード）",
            'licenseUrl' => $licenseUrl,
            'source' => 'https://commons.wikimedia.org/?curid='.$location['pageId'],
            'description' => '写真に登録された撮影地点です。地図のピンは目安です。',
            'hints' => [
                '写っている建物の形や、道がどちらに伸びているかを観察してみよう。',
                '建物の並びや交差点の形を地図と見比べてみよう。',
            ],
        ];
    }

    private function yearForEra(string $date, string $era): ?int
    {
        if (!preg_match('/\b(?:19|20)\d{2}\b/', $date, $match)) {
            return null;
        }

        $year = (int) $match[0];
        // Year-only records from 1926 and 1989 don't establish the era.
        $matches = $era === 'showa'
            ? $year >= 1927 && $year <= 1988
            : $year >= 1990 && $year <= now()->year;

        return $matches ? $year : null;
    }

    private function thumbnailUrl(?string $url): ?string
    {
        if (!$url || !preg_match('~^https://(?:thumb|upload)\.wikimedia\.org/wikipedia/commons/[^\s?#]+(?:\?[^\s#]*)?$~D', $url)) {
            return null;
        }

        return explode('?', $url, 2)[0];
    }

    private function metadata(array $metadata, string $key): string
    {
        return trim(html_entity_decode(strip_tags($metadata[$key]['value'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function query(array $params): array
    {
        $response = $this->client()->acceptJson()->get(self::API, $params + [
            'action' => 'query',
            'format' => 'json',
            'formatversion' => 2,
        ])->throw()->json();

        if (!is_array($response) || isset($response['error'])) {
            throw new UnexpectedValueException('Wikimedia Commons returned an invalid response.');
        }

        return $response['query'] ?? [];
    }

    private function client(): PendingRequest
    {
        return Http::withUserAgent('WalkQuest/1.0 (https://github.com/yuuto-miki/Google-AI-Challenge)')
            ->connectTimeout(3)->timeout(6)->withoutRedirecting();
    }
}
