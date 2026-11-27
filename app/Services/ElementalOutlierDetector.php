<?php

namespace App\Services;

/**
 * Flags outliers in parsed elemental composition reports (ElementalCompositionImporter::parse())
 * with a robust (modified) z-score per element across every sample in the batch:
 *
 *     z = 0.6745 · (x − median) / MAD
 *
 * Median/MAD aren't pulled around by the outliers themselves, so this works on small batches
 * where mean/SD would hide them. When MAD is 0 (over half the values identical) the mean absolute
 * deviation is used instead (z = (x − median) / (1.2533 · meanAD)). Non-numeric and below-LOD
 * values are ignored, and elements with fewer than MIN_VALUES usable values aren't checked.
 */
class ElementalOutlierDetector
{
    public const THRESHOLD = 3.5;

    public const MIN_VALUES = 5;

    /**
     * @param  array<int, array>  $parsedFiles
     * @return array<string, array{z: float, median: float}> keyed "{fileIndex}:{sampleIndex}:{symbol}"
     */
    public function detect(array $parsedFiles, float $threshold = self::THRESHOLD): array
    {
        $byElement = [];

        foreach ($parsedFiles as $fileIndex => $parsed) {
            $perElement = $parsed['qc']['per_element'] ?? [];
            foreach ($parsed['samples'] as $sampleIndex => $sample) {
                foreach ($sample['values'] as $symbol => $raw) {
                    $value = self::toFloat($raw);
                    if ($value === null) {
                        continue;
                    }
                    $lod = self::toFloat($perElement[$symbol]['lod_ng_g'] ?? null);
                    if ($lod !== null && $value < $lod) {
                        continue;
                    }
                    $byElement[$symbol]["{$fileIndex}:{$sampleIndex}:{$symbol}"] = $value;
                }
            }
        }

        $outliers = [];

        foreach ($byElement as $values) {
            if (count($values) < self::MIN_VALUES) {
                continue;
            }

            $median = self::median(array_values($values));
            $deviations = array_map(fn ($v) => abs($v - $median), array_values($values));
            $mad = self::median($deviations);

            if ($mad > 0) {
                $scale = $mad / 0.6745;
            } else {
                $meanAd = array_sum($deviations) / count($deviations);
                if ($meanAd == 0.0) {
                    continue;
                }
                $scale = 1.253314 * $meanAd;
            }

            foreach ($values as $key => $value) {
                $z = ($value - $median) / $scale;
                if (abs($z) > $threshold) {
                    $outliers[$key] = ['z' => $z, 'median' => $median];
                }
            }
        }

        return $outliers;
    }

    /** @param float[] $values */
    private static function median(array $values): float
    {
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }

    public static function toFloat(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (! is_string($value)) {
            return null;
        }
        $normalized = str_replace(',', '.', trim($value));

        return is_numeric($normalized) ? (float) $normalized : null;
    }
}
