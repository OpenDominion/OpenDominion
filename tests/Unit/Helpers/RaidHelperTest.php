<?php

namespace OpenDominion\Tests\Unit\Helpers;

use OpenDominion\Helpers\RaidHelper;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class RaidHelperTest extends AbstractBrowserKitTestCase
{
    /** @var RaidHelper */
    protected $raidHelper;

    protected function setUp(): void
    {
        parent::setUp();

        $this->raidHelper = $this->app->make(RaidHelper::class);
    }

    public function testBonusSchemaHasSkillAndClassKeys(): void
    {
        $schema = $this->raidHelper->getTacticBonusSchema();

        $this->assertArrayHasKey('hero_skill', $schema);
        $this->assertArrayHasKey('hero_class', $schema);
    }

    public function testValidBonusOptionsListOnlyEnabledSkillsAndClasses(): void
    {
        $options = $this->raidHelper->getValidBonusOptions();

        $this->assertContains('infiltrator', $options['hero_skills']);
        $this->assertNotContains('steward', $options['hero_skills']);
        $this->assertNotContains('cartographer', $options['hero_skills']);

        $this->assertContains('shadow', $options['hero_classes']);
        $this->assertContains('scion', $options['hero_classes']);
        $this->assertNotContains('scholar', $options['hero_classes']);
        $this->assertNotContains('infiltrator', $options['hero_classes']);
        $this->assertContains('largest-dominions', $options['daily_rankings']);
    }

    public function testDescriptionNamesBothSkillAndClassBonuses(): void
    {
        $description = $this->raidHelper->getTacticBonusDescription([
            'hero_skill' => ['infiltrator' => 1.1],
            'hero_class' => ['scholar' => 1.2],
        ]);

        $parts = explode(', ', $description);
        $this->assertCount(2, $parts);
        $this->assertStringContainsString('Infiltrator', $parts[0]);
        $this->assertStringContainsString('Scholar', $parts[1]);
    }

    public function testDescriptionFallsBackForUnknownKeys(): void
    {
        $description = $this->raidHelper->getTacticBonusDescription([
            'hero_skill' => ['retired_skill' => 1.1],
        ]);

        $this->assertStringContainsString('Retired_skill', $description);
    }
}
