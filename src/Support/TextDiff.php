<?php

namespace AmirGaberDev\BugHub\Support;

/** The lines that differ between two short files, with the unchanged ones around them left out. */
class TextDiff
{
    /** @return array<int, string> lines that start with `- ` (only in the old) or `+ ` (only in the new), in order */
    public static function lines(string $old, string $new): array
    {
        $a = preg_split('/\R/', $old);
        $b = preg_split('/\R/', $new);
        $n = count($a);
        $m = count($b);
        if ($n * $m > 4000000) {
            return ['- (' . $n . ' lines)', '+ (' . $m . ' lines)'];
        }
        $len = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $len[$i][$j] = $a[$i] === $b[$j] ? $len[$i + 1][$j + 1] + 1 : max($len[$i + 1][$j], $len[$i][$j + 1]);
            }
        }
        $out = [];
        for ($i = $j = 0; $i < $n || $j < $m;) {
            if ($i < $n && $j < $m && $a[$i] === $b[$j]) {
                $i++;
                $j++;
            } elseif ($j >= $m || ($i < $n && $len[$i + 1][$j] >= $len[$i][$j + 1])) {
                $out[] = '- ' . $a[$i++];
            } else {
                $out[] = '+ ' . $b[$j++];
            }
        }

        return $out;
    }
}
