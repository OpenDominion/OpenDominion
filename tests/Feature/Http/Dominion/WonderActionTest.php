<?php

namespace OpenDominion\Tests\Feature\Http\Dominion;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Models\RoundWonder;
use OpenDominion\Models\Wonder;
use OpenDominion\Tests\AbstractTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class WonderActionTest extends AbstractTestCase
{
    use DatabaseTransactions;

    public function testUnknownActionIsRejected(): void
    {
        $wonder = $this->createRoundWonder();

        $this->from(route('dominion.wonders'))
            ->post(route('dominion.wonders'), [
                'action' => 'unknown',
                'target_wonder' => $wonder->id,
            ])
            ->assertRedirect(route('dominion.wonders'))
            ->assertSessionHasErrors('action');
    }

    #[DataProvider('knownActions')]
    public function testKnownActionPassesValidation(string $action): void
    {
        $wonder = $this->createRoundWonder();

        $this->from(route('dominion.wonders'))
            ->post(route('dominion.wonders'), [
                'action' => $action,
                'target_wonder' => $wonder->id,
                'unit' => [1 => 0, 2 => 0, 3 => 0, 4 => 0],
            ])
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors('action');
    }

    public static function knownActions(): array
    {
        return [
            'attack' => ['attack'],
            'cyclone' => ['cyclone'],
        ];
    }

    private function createRoundWonder(): RoundWonder
    {
        $user = $this->createAndImpersonateUser();
        $round = $this->createRound('-10 days midnight');
        $this->createAndSelectDominionWithLegacyStats($user, $round);
        $wonder = Wonder::firstOrFail();

        return RoundWonder::create([
            'round_id' => $round->id,
            'wonder_id' => $wonder->id,
            'power' => $wonder->power,
        ]);
    }
}
