<?php

namespace Slimani\AiAssistant\Support;

class TextDiff
{
    /** @return list<array{0: string, 1: string}>  word by word: same, old or new */
    public static function words(string $old, string $new): array
    {
        $a = preg_split('/(?<=\s)/u', $old) ?: [];
        $b = preg_split('/(?<=\s)/u', $new) ?: [];

        if (count($a) * count($b) > 250_000) {
            return [['old', $old], ['new', $new]];
        }

        $length = array_fill(0, count($a) + 1, array_fill(0, count($b) + 1, 0));
        for ($i = count($a) - 1; $i >= 0; $i--) {
            for ($j = count($b) - 1; $j >= 0; $j--) {
                $length[$i][$j] = $a[$i] === $b[$j] ? $length[$i + 1][$j + 1] + 1 : max($length[$i + 1][$j], $length[$i][$j + 1]);
            }
        }

        $diff = [];
        $add = function (string $kind, string $word) use (&$diff): void {
            $last = array_key_last($diff);
            $last !== null && $diff[$last][0] === $kind ? $diff[$last][1] .= $word : $diff[] = [$kind, $word];
        };

        for ($i = $j = 0; $i < count($a) || $j < count($b);) {
            match (true) {
                $i < count($a) && $j < count($b) && $a[$i] === $b[$j] => [$add('same', $a[$i]), $i++, $j++],
                $i < count($a) && ($j >= count($b) || $length[$i + 1][$j] >= $length[$i][$j + 1]) => [$add('old', $a[$i]), $i++],
                default => [$add('new', $b[$j]), $j++],
            };
        }

        return $diff;
    }
}
