<?php

namespace Slimani\Assistant\Support;

/** Fixes that need no judgement: spaces, doubled words, capitals and common typing mistakes. */
class Proofreader
{
    private const array TYPOS = [
        'teh' => 'the', 'recieve' => 'receive', 'recieved' => 'received', 'seperate' => 'separate', 'adress' => 'address', 'occured' => 'occurred',
        'definately' => 'definitely', 'wich' => 'which', 'becuase' => 'because', 'untill' => 'until', 'managment' => 'management', 'developement' => 'development',
        'dont' => 'don\'t', 'doesnt' => 'doesn\'t', 'cant' => 'can\'t', 'taht' => 'that', 'thier' => 'their', 'succesful' => 'successful',
        'developpement' => 'développement', 'parmis' => 'parmi', 'malgrés' => 'malgré', 'quelque soit' => 'quel que soit',
    ];

    public static function fix(string $text): string
    {
        // Addresses and code are left exactly as they are.
        $parts = preg_split('~(https?://\S+|\S+@\S+|`[^`]*`)~u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];

        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                continue;
            }

            $part = preg_replace('/[ \t]{2,}/u', ' ', $part);
            $part = preg_replace('/ +([,.])(?=\s|$)/u', '$1', $part);
            $part = preg_replace('/,(?=\p{L})/u', ', ', $part);
            $part = preg_replace('/\b(\p{L}{2,}) \1\b/ui', '$1', $part);

            foreach (self::TYPOS as $wrong => $right) {
                $part = preg_replace_callback('/\b'.preg_quote($wrong, '/').'\b/ui', fn (array $match): string => ctype_upper($match[0][0]) ? ucfirst($right) : $right, $part);
            }

            $parts[$index] = preg_replace_callback('/([.!?]\s+)(\p{Ll})/u', fn (array $match): string => $match[1].mb_strtoupper($match[2]), $part);
        }

        $fixed = trim(implode('', $parts));

        return preg_match('/^\p{Ll}\p{L}*\s/u', $fixed) ? mb_strtoupper(mb_substr($fixed, 0, 1)).mb_substr($fixed, 1) : $fixed;
    }

    /** @return list<array{0: string, 1: string}>  word by word: same, old or new */
    public static function diff(string $old, string $new): array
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
