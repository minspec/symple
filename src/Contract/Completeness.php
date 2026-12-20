<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Whether an Observation or Assessment covered its full scope or withheld certainty.
 */
enum Completeness: string
{
    case Complete = 'complete';
    case Partial = 'partial';
    case Unknown = 'unknown';
    case Unavailable = 'unavailable';

    public static function worst(self ...$levels): self
    {
        $rank = [
            self::Complete->value => 0,
            self::Partial->value => 1,
            self::Unknown->value => 2,
            self::Unavailable->value => 3,
        ];
        $current = self::Complete;
        foreach ($levels as $level) {
            if ($rank[$level->value] > $rank[$current->value]) {
                $current = $level;
            }
        }

        return $current;
    }
}
