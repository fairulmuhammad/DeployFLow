<?php

declare(strict_types=1);

namespace App\Application\DTOs\GitHub;

/**
 * Result of processing one push webhook event (DF-035). A push that fails
 * validation is `ignored` with a coded reason and no trigger; a valid push
 * is `processed` with its validated trigger and one outcome per candidate
 * environment (possibly zero).
 */
final readonly class PushProcessingResult
{
    /**
     * @param  array<int, PushDeploymentOutcome>  $outcomes
     */
    private function __construct(
        public string $eventId,
        public string $deliveryId,
        public ?string $ignoredReason,
        public ?PushTriggerData $trigger,
        public array $outcomes,
    ) {}

    public static function ignored(string $eventId, string $deliveryId, string $reason): self
    {
        return new self($eventId, $deliveryId, $reason, null, []);
    }

    /**
     * @param  array<int, PushDeploymentOutcome>  $outcomes
     */
    public static function processed(PushTriggerData $trigger, array $outcomes): self
    {
        return new self($trigger->eventId, $trigger->deliveryId, null, $trigger, $outcomes);
    }

    public function isIgnored(): bool
    {
        return $this->ignoredReason !== null;
    }

    public function matched(): int
    {
        return count($this->outcomes);
    }

    public function deployedCount(): int
    {
        return count(array_filter(
            $this->outcomes,
            static fn (PushDeploymentOutcome $outcome): bool => ! $outcome->isSkipped() && ! $outcome->replayed,
        ));
    }

    public function replayedCount(): int
    {
        return count(array_filter(
            $this->outcomes,
            static fn (PushDeploymentOutcome $outcome): bool => ! $outcome->isSkipped() && $outcome->replayed,
        ));
    }

    public function skippedCount(): int
    {
        return count(array_filter(
            $this->outcomes,
            static fn (PushDeploymentOutcome $outcome): bool => $outcome->isSkipped(),
        ));
    }
}
