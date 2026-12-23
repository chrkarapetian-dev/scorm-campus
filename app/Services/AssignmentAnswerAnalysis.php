<?php

namespace App\Services;

/**
 * Compares wording only. Counts give the detector context and never set a percentage.
 * Keep byte offsets into the original answer for checking the model's verbatim quotes.
 */
final class AssignmentAnswerAnalysis
{
    private const WORD = '/[\p{L}\p{N}][\p{L}\p{M}\p{N}\p{Cf}՞՛՜՚՟ՙ]*/u';

    private const PHRASE_WORDS = 4;

    private int $wordCount;

    private int $sourceWordCount;

    private array $sourceExamples = [];

    /** @var list<array{int, int, string}> Start, exclusive end and normalized wording outside source matches. */
    private array $phrases = [];

    /** @param list<string> $sources Question, course title, headings and selected course texts. */
    public function __construct(private readonly string $answer, array $sources)
    {
        $sourcePhrases = [];
        foreach ($sources as $source) {
            preg_match_all(self::WORD, $source, $matches);
            foreach (self::windows($matches[0]) as $phrase) {
                $sourcePhrases[$phrase] = true;
            }
        }

        preg_match_all(self::WORD, $answer, $matches, PREG_OFFSET_CAPTURE);
        $tokens = $matches[0];
        $this->wordCount = count($tokens);
        $windows = iterator_to_array(self::windows(array_column($tokens, 0)));
        // Mark the union of matching runs. One extra word beside a copied sentence
        // must not turn the end of that sentence into independent evidence.
        $matched = array_fill(0, $this->wordCount, false);
        foreach ($windows as $start => $phrase) {
            if (isset($sourcePhrases[$phrase])) {
                for ($i = $start; $i < $start + self::PHRASE_WORDS; $i++) {
                    $matched[$i] = true;
                }
            }
        }
        $this->sourceWordCount = count(array_filter($matched));
        // Show the detector where overlap occurs, without repeating long sections of the answer.
        for ($i = 0; $i < $this->wordCount && count($this->sourceExamples) < 4; $i++) {
            if (! $matched[$i]) {
                continue;
            }
            $start = $tokens[$i][1];
            while ($matched[$i + 1] ?? false) {
                $i++;
            }
            $end = $tokens[$i][1] + strlen($tokens[$i][0]);
            $this->sourceExamples[] = mb_substr(substr($answer, $start, $end - $start), 0, 160);
        }

        foreach ($windows as $start => $phrase) {
            if (in_array(true, array_slice($matched, $start, self::PHRASE_WORDS), true) || ! preg_match('/\p{L}/u', $phrase)) {
                continue;
            }
            [$lastWord, $offset] = $tokens[$start + self::PHRASE_WORDS - 1];
            $this->phrases[] = [$tokens[$start][1], $offset + strlen($lastWord), $phrase];
        }
    }

    public function observations(): array
    {
        $sentences = [];
        $openings = [];
        foreach (preg_split('/[!?։…\r\n]+|[.․](?!\p{N})/u', $this->answer) as $sentence) {
            preg_match_all(self::WORD, $sentence, $matches);
            if ($matches[0] === []) {
                continue;
            }
            $sentences[] = self::normalize(implode(' ', $matches[0]));
            if (count($matches[0]) >= 3) {
                $openings[] = self::normalize(implode(' ', array_slice($matches[0], 0, 3)));
            }
        }

        return [
            'characters' => mb_strlen($this->answer),
            'words' => $this->wordCount,
            'source_matched_words' => $this->sourceWordCount,
            'source_match_examples' => $this->sourceExamples,
            'sentences' => count($sentences),
            'repeated_sentences' => count($sentences) - count(array_unique($sentences)),
            'repeated_three_word_openings' => count($openings) - count(array_unique($openings)),
        ];
    }

    /** @param list<string> $quotes Verbatim quotes from distinct categories. */
    public function hasIndependentQuotes(array $quotes): bool
    {
        $previous = [];
        foreach ($quotes as $quote) {
            $current = $this->passages($quote);
            foreach ($current as $a) {
                foreach ($previous as $b) {
                    if (($a['firstEnd'] <= $b['lastStart'] || $b['firstEnd'] <= $a['lastStart'])
                        && array_diff_key($a['phrases'], $b['phrases']) && array_diff_key($b['phrases'], $a['phrases'])) {
                        return true;
                    }
                }
            }
            $previous = array_merge($previous, $current);
        }

        return false;
    }

    /** @return list<array{firstEnd: int, lastStart: int, phrases: array<string, true>}> */
    private function passages(string $quote): array
    {
        $passages = [];
        $offset = $first = 0;
        while (($start = strpos($this->answer, $quote, $offset)) !== false) {
            $offset = $start + 1;
            $end = $start + strlen($quote);
            // Occurrences and word windows are both in reading order.
            while (isset($this->phrases[$first]) && $this->phrases[$first][0] < $start) {
                $first++;
            }
            $phrases = [];
            for ($i = $first; isset($this->phrases[$i]) && $this->phrases[$i][1] <= $end; $i++) {
                $phrases[$this->phrases[$i][2]] = true;
            }
            if ($phrases === []) {
                continue;
            }
            // For identical wording only the earliest and latest occurrences can
            // improve separation from a quote in a different category.
            $key = implode("\n", array_keys($phrases));
            $passages[$key] ??= ['firstEnd' => $end, 'phrases' => $phrases];
            $passages[$key]['lastStart'] = $start;
        }

        return array_values($passages);
    }

    private static function windows(array $words): \Generator
    {
        $words = array_map(self::normalize(...), $words);
        for ($i = 0; $i <= count($words) - self::PHRASE_WORDS; $i++) {
            yield $i => implode(' ', array_slice($words, $i, self::PHRASE_WORDS));
        }
    }

    private static function normalize(string $text): string
    {
        // Armenian stress and question marks can sit inside a word. Fold և, եւ and ԵՎ alike.
        $text = preg_replace('/[\p{Cf}՞՛՜՚՟ՙ]/u', '', $text);

        return str_replace('եվ', 'եւ', mb_convert_case($text, MB_CASE_FOLD));
    }
}
