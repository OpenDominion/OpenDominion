<div class="col-3 text-end">
    {{ $field['label'] }}
</div>
<div class="col-3 text-start">
    <input type="number"
            step="any"
            name="calc[{{ $field['name'] }}]"
            class="form-control text-center"
            placeholder="0"
            min="0"
            @if ($field['max'] !== null) max="{{ $field['max'] }}" @endif
            data-current="{{ $field['current'] }}"
            data-incoming="{{ $field['incoming'] }}"
            value="{{ $field['useIncoming'] ? ($field['incoming'] ?? $field['current']) : $field['current'] }}" />
</div>
