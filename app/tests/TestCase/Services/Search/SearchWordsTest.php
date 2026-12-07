<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\Search;

use App\Services\Search\SearchWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SearchWordsTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('texts')]
    public function testSplitsTextIntoWordsToMatch(string $text, array $expected): void
    {
        $this->assertSame($expected, SearchWords::of($text));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function texts(): array
    {
        return [
            'spaces' => ['Stargate  Practice', ['Stargate', 'Practice']],
            'stop words dropped' => ['the practice of Stargate', ['practice', 'Stargate']],
            'only stop words kept' => ['of the', ['of', 'the']],
            'edge punctuation dropped' => ['"Stargate," (Chivalric)!', ['Stargate', 'Chivalric']],
            'inner punctuation kept' => ["Queen's Armored-and-Rapier", ["Queen's", 'Armored-and-Rapier']],
            'email kept whole' => ['agatha@ampdemo.com.', ['agatha@ampdemo.com']],
            'separators split' => ['Stargate,Practice/Rapier;Melee|Fencing', ['Stargate', 'Practice', 'Rapier', 'Melee', 'Fencing']],
            'operators are plain text' => ['+Stargate -rapier', ['Stargate', 'rapier']],
            'lone symbols dropped' => ['Stargate & Practice - 2027', ['Stargate', 'Practice', '2027']],
            'repeats once, first spelling' => ['Stargate stargate STARGATE', ['Stargate']],
            'only punctuation falls back to the text' => ['%%', ['%%']],
            'thorn kept' => ['Þorvald', ['Þorvald']],
            'at most six words' => ['one two three four five six seven', ['one', 'two', 'three', 'four', 'five', 'six']],
        ];
    }
}
