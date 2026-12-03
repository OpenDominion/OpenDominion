<?php

namespace OpenDominion\Console\Commands\Game;

use Illuminate\Console\Command;
use OpenDominion\Console\Commands\CommandInterface;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Factories\DominionFactory;
use OpenDominion\Helpers\AIHelper;
use OpenDominion\Models\Race;
use OpenDominion\Models\Round;
use OpenDominion\Services\Dominion\AIService;
use OpenDominion\Services\Dominion\QueueService;
use OpenDominion\Services\Dominion\TickService;
use RuntimeException;

class AISpawnCommand extends Command implements CommandInterface
{
    /** @var string The name and signature of the console command. */
    protected $signature = 'game:ai:spawn
                             {--round= : Round ID}
                             {--race= : Race name or key}
                             {--count=1 : Number of non-player dominions to spawn}
                             {--type=explorer : Bot strategy (explorer or attacker)}
                             {--land= : Starting land size (defaults to the standard bot distribution)}
                             {--prestige= : Starting prestige (defaults to the standard starting prestige)}';

    /** @var string The console command description. */
    protected $description = 'Spawns non-player dominions of a race in The Graveyard';

    /**
     * {@inheritdoc}
     */
    public function handle(): void
    {
        $aiHelper = app(AIHelper::class);
        $aiService = app(AIService::class);
        $dominionFactory = app(DominionFactory::class);
        $queueService = app(QueueService::class);
        $tickService = app(TickService::class);

        $roundId = $this->option('round');
        $raceName = $this->option('race');
        $type = $this->option('type');
        $count = (int) $this->option('count');
        $land = $this->option('land');
        $prestige = $this->option('prestige');

        if ($roundId === null || $raceName === null) {
            throw new RuntimeException('Both --round and --race are required');
        }

        if (!in_array($type, [AIHelper::STRATEGY_EXPLORER, AIHelper::STRATEGY_ATTACKER], true)) {
            throw new RuntimeException(sprintf('Invalid type "%s", expected explorer or attacker', $type));
        }

        if ($count < 1) {
            throw new RuntimeException('Count must be at least 1');
        }

        if ($land !== null && (int) $land < 1) {
            throw new RuntimeException('Land must be at least 1');
        }

        if ($prestige !== null && (!is_numeric($prestige) || (int) $prestige < 0)) {
            throw new RuntimeException('Prestige must be at least 0');
        }

        // Bots may use races players can't pick; names win over keys, since retired races keep the plain keys
        $race = Race::where('name', $raceName)->first() ?? Race::where('key', $raceName)->first();

        if ($race === null) {
            throw new RuntimeException(sprintf('No race found for "%s"', $raceName));
        }

        if ($type === AIHelper::STRATEGY_ATTACKER && !$aiHelper->isAttackerRace($race)) {
            throw new RuntimeException(sprintf(
                '%s is not supported as an attacker, supported races: %s',
                $race->name,
                implode(', ', $aiHelper->getAttackerRaces())
            ));
        }

        $round = Round::find($roundId);

        if ($round === null) {
            throw new RuntimeException(sprintf('No round found with ID %s', $roundId));
        }

        $graveyard = $round->graveyard();
        if ($graveyard === null) {
            throw new RuntimeException(sprintf('Round %s has no graveyard realm', $round->name));
        }

        $spawned = 0;
        for ($i = 0; $i < $count; $i++) {
            $landSize = $land !== null ? (int) $land : $dominionFactory->getRandomNonPlayerLandSize();

            try {
                $specRatio = $type === AIHelper::STRATEGY_ATTACKER ? $aiHelper->getAttackerStartingSpecRatio($race) : null;
                $dominion = $dominionFactory->createRandomNonPlayer($graveyard, $race, $landSize, $specRatio);
            } catch (GameException $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }

            if ($dominion === null) {
                $this->warn('Unable to find an unused name, skipping one dominion');
                continue;
            }

            if ($prestige !== null) {
                $dominion->update(['prestige' => (int) $prestige]);

                $prestigeCap = max($landSize, 250);
                if ((int) $prestige > $prestigeCap) {
                    $this->warn(sprintf('Prestige is capped at land size, %s will start with %d prestige', $dominion->name, $prestigeCap));
                }
            }

            if ($type === AIHelper::STRATEGY_ATTACKER) {
                $dominion->update($aiHelper->getAttackerStartingAttributes($dominion));
                $startingOffense = $aiHelper->getAttackerStartingOffenseUnit($race);
                foreach ($aiHelper->getAttackerIncomingOffense() as $hours => $amount) {
                    $queueService->queueResources('training', $dominion, ["military_{$startingOffense}" => $amount], $hours);
                }
            }

            // Tick ahead
            $tickService->precalculateTick($dominion);
            $tickService->performTick($round, $dominion);

            $dominion->refresh();
            $dominion->ai_enabled = true;
            if ($type === AIHelper::STRATEGY_ATTACKER) {
                $config = $aiHelper->generateAttackerConfig($race);
                $config['next_attack_at'] = $aiService->addAttackInterval(now(), null)->timestamp;
                $dominion->ai_config = $config;
            } else {
                $dominion->ai_config = $aiHelper->generateConfig($race);
            }
            $dominion->save();

            $spawned++;
            $this->info(sprintf('Spawned %s %s #%d: %s (%d acres)', $race->name, $type, $dominion->id, $dominion->name, $landSize));
        }

        $this->info(sprintf('Spawned %d of %d %s %s dominion(s) in %s', $spawned, $count, $race->name, $type, $round->name));
    }
}
