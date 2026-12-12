<?php

namespace OpenDominion\Http\Requests\Staff\Administrator;

use Closure;
use Illuminate\Validation\Rule;
use OpenDominion\Helpers\BuildingHelper;
use OpenDominion\Helpers\RoundPerkHelper;
use OpenDominion\Http\Requests\AbstractRequest;

class SaveRoundPerkRequest extends AbstractRequest
{
    /**
     * {@inheritdoc}
     */
    public function rules(): array
    {
        $roundPerkHelper = app(RoundPerkHelper::class);

        return [
            'key' => ['required', 'string', Rule::in(array_keys($roundPerkHelper->getPerkTypes()))],
            'value' => ['required', 'string', 'max:191', $this->buildingValueRule($roundPerkHelper)],
            'alignment' => ['nullable', 'string', Rule::in($roundPerkHelper->getAlignments())],
            'from_day' => ['nullable', 'integer', 'min:1'],
            'until_day' => ['nullable', 'integer', 'min:1', Rule::when($this->filled('from_day'), 'gte:from_day')],
            'name' => ['nullable', 'string', 'max:191'],
            'description' => ['nullable', 'string', 'max:191'],
        ];
    }

    /**
     * Building perks must name exactly one known building key, so each
     * building toggled in a round has its own perk name and description.
     */
    protected function buildingValueRule(RoundPerkHelper $roundPerkHelper): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($roundPerkHelper) {
            if (!in_array($this->input('key'), $roundPerkHelper->getBuildingPerkKeys(), true)) {
                return;
            }

            $buildingType = trim((string) $value);

            if (!in_array($buildingType, app(BuildingHelper::class)->getBuildingTypes(), true)) {
                $fail('Value must be a single building key, such as forest_haven.');
            }
        };
    }

    /**
     * {@inheritdoc}
     */
    public function messages(): array
    {
        return [
            'key.in' => 'That perk type is not supported.',
            'alignment.in' => 'Alignment must be good, evil, or blank for everyone.',
            'until_day.gte' => 'The until day must be on or after the from day.',
        ];
    }
}
