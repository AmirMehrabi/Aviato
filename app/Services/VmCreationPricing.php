<?php

namespace App\Services;

final readonly class VmCreationPricing
{
    public function __construct(
        public bool $enabled,
        public float $percentage,
        public string $enabledSource,
        public string $percentageSource,
    ) {}

    public function amount(int $monthlyPrice): int
    {
        return $this->enabled ? (int) round($monthlyPrice * $this->percentage / 100) : 0;
    }

    public function minimumBalance(int $monthlyPrice): int
    {
        return max((int) ceil($monthlyPrice / 2), $this->amount($monthlyPrice));
    }

    public function sources(): array
    {
        return ['enabled' => $this->enabledSource, 'percentage' => $this->percentageSource];
    }
}
