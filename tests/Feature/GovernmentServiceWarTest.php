<?php

namespace OpenDominion\Tests\Feature;

use OpenDominion\Models\Realm;
use OpenDominion\Models\RealmWar;
use OpenDominion\Services\Dominion\GovernmentService;
use OpenDominion\Tests\AbstractTestCase;

class GovernmentServiceWarTest extends AbstractTestCase
{
    protected GovernmentService $governmentService;

    protected Realm $realm;

    protected Realm $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->governmentService = app(GovernmentService::class);

        $round = $this->createRound('-10 days');
        $this->realm = $this->createRealm($round, 'good');
        $this->target = $this->createRealm($round, 'evil');
    }

    protected function createWar(Realm $source, Realm $target, ?string $inactiveAt = null): RealmWar
    {
        return RealmWar::create([
            'source_realm_id' => $source->id,
            'target_realm_id' => $target->id,
            'active_at' => now()->subDays(2),
            'inactive_at' => $inactiveAt === null ? null : now()->modify($inactiveAt),
        ]);
    }

    public function testCannotAttackWondersWithoutWar(): void
    {
        $this->assertFalse($this->governmentService->canAttackWonders($this->realm, $this->target));
    }

    public function testCanAttackWondersWithOutgoingEscalatedWar(): void
    {
        $this->createWar($this->realm, $this->target);

        $this->assertTrue($this->governmentService->canAttackWonders($this->realm, $this->target));
        $this->assertTrue($this->governmentService->canAttackWonders($this->target, $this->realm));
    }

    public function testCannotAttackWondersWhenOnlyWarIsCancelling(): void
    {
        $this->createWar($this->realm, $this->target, '+12 hours');

        $this->assertFalse($this->governmentService->canAttackWonders($this->realm, $this->target));
        $this->assertFalse($this->governmentService->canAttackWonders($this->target, $this->realm));
    }

    public function testCanAttackWondersWhenOwnWarIsCancellingButIncomingWarIsActive(): void
    {
        $this->createWar($this->realm, $this->target, '+12 hours');
        $this->createWar($this->target, $this->realm);

        $this->assertTrue($this->governmentService->canAttackWonders($this->realm, $this->target));
        $this->assertTrue($this->governmentService->canAttackWonders($this->target, $this->realm));
    }
}
