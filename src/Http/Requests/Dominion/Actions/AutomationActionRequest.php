<?php

namespace OpenDominion\Http\Requests\Dominion\Actions;

use OpenDominion\Http\Requests\Dominion\AbstractDominionRequest;

class AutomationActionRequest extends AbstractDominionRequest
{
    /**
     * {@inheritdoc}
     */
    public function rules(): array
    {
        $amountRule = in_array($this->input('action'), ['bank', 'invest'], true)
            ? 'nullable|integer|min:0|max:999999999'
            : 'required_unless:action,spell,action,daily_bonus|nullable|integer|max:99999';

        return [
            'tick' => 'required|integer',
            'action' => 'required|in:bank,construct,daily_bonus,draft_rate,explore,invest,release,rezone,spell,train',
            'key' => 'required_unless:action,draft_rate,action,release',
            'key2' => 'required_if:action,rezone,bank,invest',
            'amount' => $amountRule,
        ];
    }

    public function messages(): array
    {
        return [
            'key.required_unless' => 'A selection is required for this action.',
            'key2.required_if' => 'A target selection is required for this action.',
            'amount.required_unless' => 'An amount is required for this action.',
        ];
    }
}
