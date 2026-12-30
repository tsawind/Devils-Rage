<?php

declare(strict_types=1);

namespace App\Support;

/**
 * 30 Dec: what a jump-drive ship can do, by its ship group (numbers from the SDE): base range,
 * isotopes per light year, whether gates let it into highsec, the smallest hole it fits, and
 * which cynos it can land on.
 */
final readonly class JumpHull
{
    private const array GROUPS = [
        898 => ['Black Ops', 4.0, 700, true, 'large', 'any cyno (covert too)'],
        485 => ['Dreadnought', 3.5, 3000, false, 'xlarge', 'a normal cyno'],
        4594 => ['Lancer Dreadnought', 4.0, 3000, false, 'xlarge', 'a normal cyno'],
        547 => ['Carrier', 3.5, 3000, false, 'xlarge', 'a normal cyno'],
        5120 => ['Command Carrier', 3.75, 3000, false, 'xlarge', 'a normal cyno'],
        1538 => ['Force Auxiliary', 3.5, 3000, false, 'xlarge', 'a normal cyno'],
        659 => ['Supercarrier', 3.0, 3000, false, 'xlarge', 'a normal cyno'],
        30 => ['Titan', 3.0, 3000, false, 'xlarge', 'a normal cyno'],
        883 => ['Rorqual', 5.0, 4000, false, 'xlarge', 'a normal or industrial cyno'],
        902 => ['Jump Freighter', 5.0, null, true, 'xlarge', 'a normal or industrial cyno'],
    ];

    public function __construct(
        public string $label,
        public float $baseLy,
        public ?int $fuelPerLy,
        public bool $highsec,
        public string $needsHole,
        public string $cyno,
    ) {}

    public static function ofGroup(?int $groupId): ?self
    {
        return isset(self::GROUPS[$groupId ?? 0]) ? new self(...self::GROUPS[$groupId]) : null;
    }

    public function range(int $jumpDriveCalibration): float
    {
        return JumpPlanner::range($this->baseLy, $jumpDriveCalibration);
    }

    /** Isotopes for a jump (Jump Fuel Conservation: 10% less per level); null where the hull's other skills count too. */
    public function fuel(float $lightyears, int $fuelConservation): ?int
    {
        return $this->fuelPerLy === null ? null : (int) ceil($lightyears * $this->fuelPerLy * (1 - 0.1 * max(0, min(5, $fuelConservation))));
    }
}
