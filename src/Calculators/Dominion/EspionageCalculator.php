<?php

namespace OpenDominion\Calculators\Dominion;

use Illuminate\Support\Collection;
use OpenDominion\Helpers\EspionageHelper;
use OpenDominion\Models\Dominion;

class EspionageCalculator
{
    /** @var EspionageHelper */
    protected $espionageHelper;

    /**
     * EspionageCalculator constructor.
     *
     * @param EspionageHelper $espionageHelper
     */
    public function __construct(EspionageHelper $espionageHelper)
    {
        $this->espionageHelper = $espionageHelper;
    }

    public function canPerform(Dominion $dominion, string $operation): bool
    {
        $spyStrengthCost = 5;

        if ($this->espionageHelper->isInfoGatheringOperation($operation)) {
            $spyStrengthCost = 2;
        }

        return ($dominion->spy_strength >= 30);
    }

    /**
     * Whether a war operation is performed as a black operation for this dominion,
     * granted by a "{operation key}_black_op" round perk or hero perk.
     *
     * @param Dominion $dominion
     * @param string $operationKey
     * @return bool
     */
    public function isConvertedToBlackOperation(Dominion $dominion, string $operationKey): bool
    {
        if (!$this->espionageHelper->isWarOperation($operationKey)) {
            return false;
        }

        $perkKey = "{$operationKey}_black_op";

        if ($dominion->getRoundPerkValue($perkKey) > 0) {
            return true;
        }

        return ($dominion->hero !== null && $dominion->hero->getPerkValue($perkKey) > 0);
    }

    /**
     * @param Dominion $dominion
     * @param string $operationKey
     * @return bool
     */
    public function isWarOperation(Dominion $dominion, string $operationKey): bool
    {
        return $this->espionageHelper->isWarOperation($operationKey)
            && !$this->isConvertedToBlackOperation($dominion, $operationKey);
    }

    /**
     * @param Dominion $dominion
     * @param string $operationKey
     * @return bool
     */
    public function isBlackOperation(Dominion $dominion, string $operationKey): bool
    {
        return $this->espionageHelper->isBlackOperation($operationKey)
            || $this->isConvertedToBlackOperation($dominion, $operationKey);
    }

    /**
     * War operations for this dominion, excluding any converted to black operations.
     *
     * @param Dominion $dominion
     * @return Collection<int, array<string, mixed>>
     */
    public function getWarOperations(Dominion $dominion): Collection
    {
        return $this->espionageHelper->getWarOperations()
            ->reject(fn (array $operation) => $this->isConvertedToBlackOperation($dominion, $operation['key']))
            ->values();
    }

    /**
     * Black operations for this dominion, including any converted war operations.
     *
     * @param Dominion $dominion
     * @return Collection<int, array<string, mixed>>
     */
    public function getBlackOperations(Dominion $dominion): Collection
    {
        return $this->espionageHelper->getBlackOperations()
            ->merge(
                $this->espionageHelper->getWarOperations()
                    ->filter(fn (array $operation) => $this->isConvertedToBlackOperation($dominion, $operation['key']))
            )
            ->values();
    }
}
