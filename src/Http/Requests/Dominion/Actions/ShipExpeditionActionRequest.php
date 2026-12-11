<?php

namespace OpenDominion\Http\Requests\Dominion\Actions;

use OpenDominion\Http\Requests\Dominion\AbstractDominionRequest;

/**
 * A treasure hunt always sends every treasure ship at home, so it takes no input.
 */
class ShipExpeditionActionRequest extends AbstractDominionRequest
{
    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [];
    }
}
