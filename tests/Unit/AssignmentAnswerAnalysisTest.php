<?php

namespace Tests\Unit;

use App\Services\AssignmentAnswerAnalysis;
use PHPUnit\Framework\TestCase;

class AssignmentAnswerAnalysisTest extends TestCase
{
    public function test_another_occurrence_can_supply_a_non_overlapping_quote_in_either_order(): void
    {
        $first = 'Ահա ձեր հարցի պատասխանը';
        $second = 'պատասխանը կարող եմ նաև կրճատել';
        $answer = "$first կարող եմ նաև կրճատել։";
        $this->assertFalse((new AssignmentAnswerAnalysis($answer, []))->hasIndependentQuotes([$first, $second]));

        $analysis = new AssignmentAnswerAnalysis("$answer {$first}։", []);
        $this->assertTrue($analysis->hasIndependentQuotes([$first, $second]));
        $this->assertTrue($analysis->hasIndependentQuotes([$second, $first]));
        $this->assertFalse($analysis->hasIndependentQuotes([$first]));
    }

    public function test_repeating_the_same_wording_in_a_longer_quote_is_one_signal(): void
    {
        $short = 'ջրի և օդի որակը';
        $long = 'Մենք չափում ենք ջրի ԵՎ օդի որակը';
        $analysis = new AssignmentAnswerAnalysis("{$short}։ {$long}։", []);

        $this->assertFalse($analysis->hasIndependentQuotes([$short, $long]));
    }

    public function test_source_runs_are_counted_once_and_never_join_separate_references(): void
    {
        $source = 'Ինչպե՞ս են փոխվում օդի և ջրի որակի ցուցանիշները';
        $quote = "Ինչպես են փոխվում օ\u{200B}դի եւ ջրի որակի ցուցանիշները";
        $other = 'Պահպանեք մեր բնական պաշարները';
        $analysis = new AssignmentAnswerAnalysis("{$quote}։ {$other}։", [$source, 'Պահպանեք մեր', 'բնական պաշարները']);
        $observations = $analysis->observations();

        $this->assertSame(12, $observations['words']);
        $this->assertSame(8, $observations['source_matched_words']);
        $this->assertSame([$quote], $observations['source_match_examples']);
    }

    public function test_repeated_openings_are_distinct_from_repeated_sentences(): void
    {
        $answer = "Ինչպե՞ս ենք մենք չափում որակը։\n\nԻնչպե՞ս ենք մենք խնայում ջուրը։ ԻՆՉՊԵՍ ենք մենք խնայում ջուրը։";
        $observations = (new AssignmentAnswerAnalysis($answer, []))->observations();

        $this->assertSame(3, $observations['sentences']);
        $this->assertSame(2, $observations['repeated_three_word_openings']);
        $this->assertSame(1, $observations['repeated_sentences']);
        $this->assertSame([], $observations['source_match_examples']);
    }
}
