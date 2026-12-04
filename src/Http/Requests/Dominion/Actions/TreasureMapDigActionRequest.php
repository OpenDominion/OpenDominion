<?php

namespace OpenDominion\Http\Requests\Dominion\Actions;

use OpenDominion\Http\Requests\Dominion\AbstractDominionRequest;

class TreasureMapDigActionRequest extends AbstractDominionRequest
{
    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        $lastSite = config('relics.treasure_maps.sites') - 1;

        return [
            'site' => "required|integer|between:0,{$lastSite}",
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function messages()
    {
        return [
            'site.required' => 'Choose a place to dig.',
            'site.integer' => 'Choose a place on the map to dig.',
            'site.between' => 'There is no such place on the map.',
        ];
    }
}
