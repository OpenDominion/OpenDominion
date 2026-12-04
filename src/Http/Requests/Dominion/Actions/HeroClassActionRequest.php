<?php

namespace OpenDominion\Http\Requests\Dominion\Actions;

use OpenDominion\Http\Requests\Dominion\AbstractDominionRequest;

class HeroClassActionRequest extends AbstractDominionRequest
{
    /**
     * {@inheritdoc}
     */
    public function rules(): array
    {
        return [
            'class' => 'required|string',
            'upgrades' => 'array',
            'upgrades.*' => 'array',
            'upgrades.*.*' => 'string',
        ];
    }
}
