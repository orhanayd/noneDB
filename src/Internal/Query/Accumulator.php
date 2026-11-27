<?php

// Sums of numbers: ints exact while they fit, floats compensated (Neumaier)

namespace noneDB\Internal\Query;

use function abs, is_finite, is_float, is_int, is_numeric, is_string;

/**
 * The numbers of sum(), avg(), having() and aggregate(): ints, finite floats and numeric strings with a finite
 * number. Ints are added exactly while the sum fits in an int; from the first overflow, or with any float, the sum
 * is a float: the Neumaier-compensated sum of every number, so its error does not grow with the count or depend on
 * the order (ten times 0.1 is 1.0).
 * @internal
 */
final class Accumulator
{
    /** @var int Numbers added */
    public $count = 0;
    /** @var int The exact sum of the ints not yet moved into the float sum */
    private $int = 0;
    /** @var bool A float was added or the int sum overflowed: the result is a float */
    private $float = false;
    /** @var float Float sum and its compensation */
    private $sum = 0.0;
    private $compensation = 0.0;

    /**
     * The number of a value: an int, a finite float, or the number of a numeric string when it is finite; else null
     * @return int|float|null
     */
    public static function number($value)
    {
        if (is_string($value)) {
            if (!is_numeric($value)) {
                return null;
            }
            $value += 0;
        }
        if (is_int($value) || (is_float($value) && is_finite($value))) {
            return $value;
        }
        return null;
    }

    /**
     * Add a value when it is a number (anything else is left out)
     */
    public function add($value): void
    {
        if (!is_int($value)) {
            $value = self::number($value);
            if ($value === null) {
                return;
            }
        }
        if (is_int($value)) {
            $sum = $this->int + $value;
            if (is_int($sum)) {
                $this->int = $sum;
            } else {
                // Overflow: the int part goes into the float sum, the result is a float from now on
                $this->addFloat((float)$this->int);
                $this->addFloat((float)$value);
                $this->int = 0;
                $this->float = true;
            }
        } else {
            $this->addFloat($value);
            $this->float = true;
        }
        $this->count++;
    }

    private function addFloat(float $value): void
    {
        $total = $this->sum + $value;
        if (abs($this->sum) >= abs($value)) {
            $this->compensation += ($this->sum - $total) + $value;
        } else {
            $this->compensation += ($value - $total) + $this->sum;
        }
        $this->sum = $total;
    }

    /**
     * The sum: an int while every number was an int and the sum fits, else a float (0 when nothing was added)
     * @return int|float
     */
    public function sum(): int|float
    {
        if (!$this->float) {
            return $this->int;
        }
        $copy = clone $this;
        $copy->addFloat((float)$this->int);
        return $copy->sum + $copy->compensation;
    }

    /**
     * The mean as a float (0.0 when nothing was added)
     */
    public function avg(): float
    {
        return $this->count === 0 ? 0.0 : $this->sum() / $this->count;
    }
}
