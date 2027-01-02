<?php

declare(strict_types=1);

namespace App\Services\TripPlanner;

/**
 * The country a point in Europe lies in, by the borders of the countries:
 * those of Natural Earth (public domain), in resources/geo.
 */
class CountryBorders
{
    /** The edges of the borders are kept per band of latitude of this many degrees, so that a point is compared with few. */
    private const BAND = 0.05;

    /** @var array<string, list<list<array{float, float}>>>|null The rings of each country: points of latitude and longitude. */
    private static ?array $rings = null;

    /** @var array<int, array<string, list<array{float, float, float, float}>>> The edges in a band, by country. */
    private static array $bands = [];

    /**
     * The ISO 2 code of the country of a point; null at sea or outside Europe.
     */
    public static function at(float $latitude, float $longitude): ?string
    {
        foreach (self::band((int) floor($latitude / self::BAND)) as $country => $edges) {
            $inside = false;

            foreach ($edges as [$lat1, $lon1, $lat2, $lon2]) {
                if (($lat1 > $latitude) !== ($lat2 > $latitude)
                    && $longitude < ($lon2 - $lon1) * ($latitude - $lat1) / ($lat2 - $lat1) + $lon1) {
                    $inside = ! $inside;
                }
            }

            if ($inside) {
                return $country;
            }
        }

        return null;
    }

    /**
     * @return array<string, list<array{float, float, float, float}>>
     */
    private static function band(int $band): array
    {
        if (isset(self::$bands[$band])) {
            return self::$bands[$band];
        }

        $south = $band * self::BAND;
        $north = $south + self::BAND;
        $edges = [];

        foreach (self::rings() as $country => $rings) {
            foreach ($rings as $ring) {
                $previous = $ring[count($ring) - 1];

                foreach ($ring as $point) {
                    if (min($previous[0], $point[0]) <= $north && max($previous[0], $point[0]) >= $south) {
                        $edges[$country][] = [...$previous, ...$point];
                    }

                    $previous = $point;
                }
            }
        }

        return self::$bands[$band] = $edges;
    }

    /**
     * @return array<string, list<list<array{float, float}>>>
     */
    private static function rings(): array
    {
        return self::$rings ??= array_map(
            fn (array $rings) => array_map(Geo::decodePolyline(...), $rings),
            json_decode((string) file_get_contents(resource_path('geo/country-borders.json')), true, flags: JSON_THROW_ON_ERROR),
        );
    }
}
