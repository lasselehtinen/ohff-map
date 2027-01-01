<?php

namespace App\Services;

class Tm35FinConverter
{
    /**
     * GRS80 ellipsoid.
     */
    private const SEMI_MAJOR_AXIS = 6378137.0;

    private const FLATTENING = 1 / 298.257222101;

    /**
     * ETRS-TM35FIN (EPSG:3067) projection.
     */
    private const CENTRAL_MERIDIAN = 27;

    private const SCALE = 0.9996;

    private const FALSE_EASTING = 500000;

    /**
     * Convert coordinates to ETRS-TM35FIN with the Krüger series of the Transverse Mercator projection.
     *
     * WGS 84 is treated as ETRS89. They differ by less than a metre in Finland, which is
     * within the accuracy of the reference coordinates.
     *
     * @return array{northing: string, easting: string} Metres with two decimals
     */
    public static function convert(float $latitude, float $longitude): array
    {
        $n = self::FLATTENING / (2 - self::FLATTENING);
        $eccentricity = sqrt(self::FLATTENING * (2 - self::FLATTENING));
        $radius = self::SEMI_MAJOR_AXIS / (1 + $n) * (1 + $n ** 2 / 4 + $n ** 4 / 64);
        $coefficients = [
            1 => $n / 2 - 2 * $n ** 2 / 3 + 5 * $n ** 3 / 16,
            2 => 13 * $n ** 2 / 48 - 3 * $n ** 3 / 5,
            3 => 61 * $n ** 3 / 240,
        ];

        $phi = deg2rad($latitude);
        $lambda = deg2rad($longitude - self::CENTRAL_MERIDIAN);

        // From the ellipsoid to a sphere, and from the sphere to a plane
        $t = sinh(atanh(sin($phi)) - $eccentricity * atanh($eccentricity * sin($phi)));
        $xi = atan2($t, cos($lambda));
        $eta = atanh(sin($lambda) / sqrt(1 + $t ** 2));

        // Correct for the shape of the ellipsoid
        $x = $xi;
        $y = $eta;

        foreach ($coefficients as $j => $coefficient) {
            $x += $coefficient * sin(2 * $j * $xi) * cosh(2 * $j * $eta);
            $y += $coefficient * cos(2 * $j * $xi) * sinh(2 * $j * $eta);
        }

        return [
            'northing' => sprintf('%.2F', self::SCALE * $radius * $x),
            'easting' => sprintf('%.2F', self::FALSE_EASTING + self::SCALE * $radius * $y),
        ];
    }
}
