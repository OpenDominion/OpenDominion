@extends('layouts.staff')

@section('page-header', 'Edit Tactic')

@section('content')
    <div class="card">
        <div class="card-header">
            <span class="card-title">Edit Tactic: {{ $tactic->name }}</span>
        </div>
        <form action="{{ route('staff.administrator.raids.objectives.tactics.edit', [$raid, $objective, $tactic]) }}" method="POST">
            @csrf

            <div class="card-body">
                <div class="row">
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label for="type">Tactic Type *</label>
                            <select name="type" id="type" class="form-select" required>
                                <option value="">Select a type...</option>
                                @foreach ($tacticTypes as $type)
                                    <option value="{{ $type }}" {{ (old('type', $tactic->type) == $type) ? 'selected' : '' }}>
                                        {{ ucfirst($type) }}
                                    </option>
                                @endforeach
                            </select>
                            @if ($errors->has('type'))
                                <span class="form-text text-red">{{ $errors->first('type') }}</span>
                            @endif
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="mb-3">
                            <label for="name">Tactic Name *</label>
                            <input type="text" name="name" id="name" class="form-control" value="{{ old('name', $tactic->name) }}" required>
                            @if ($errors->has('name'))
                                <span class="form-text text-red">{{ $errors->first('name') }}</span>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-12">
                        <div class="mb-3">
                            <label for="attributes">Attributes (JSON) *</label>
                            <textarea name="attributes" id="attributes" class="form-control" rows="10" required>{{ old('attributes', json_encode($tactic->attributes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) }}</textarea>
                            <small class="text-muted">
                                Modify the JSON attributes as needed for this tactic.
                            </small>
                            @if ($errors->has('attributes'))
                                <span class="form-text text-red">{{ $errors->first('attributes') }}</span>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-12">
                        <div class="mb-3">
                            <label for="bonuses">Bonuses (JSON)</label>
                            <textarea name="bonuses" id="bonuses" class="form-control" rows="6">{{ old('bonuses', json_encode($tactic->bonuses ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) }}</textarea>
                            <small class="text-muted">
                                <strong>Format:</strong> {"hero_skill": {"infiltrator": 1.25}, "hero_class": {"shadow": 1.1}, "race": {"halfling": 1.2}, "tech": {"tech_13_1": 1.15}}
                                <br>
                                hero_skill applies to any skill the hero has ranked; hero_class applies to the hero's current class.
                                <br>
                                Multipliers: 1.2 = 20% bonus, 0.9 = 10% penalty. Multiple bonuses do not stack.
                            </small>
                            @if ($errors->has('bonuses'))
                                <span class="form-text text-red">{{ $errors->first('bonuses') }}</span>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            <div class="card-footer">
                <button type="submit" class="btn btn-primary">
                    <i class="fa fa-check"></i> Save Changes
                </button>
                <a href="{{ route('staff.administrator.raids.objectives.show', [$raid, $objective]) }}" class="btn btn-secondary">
                    <i class="fa fa-times"></i> Cancel
                </a>
            </div>
        </form>
    </div>
@endsection

@push('page-styles')
    <style>
        textarea#attributes,
        textarea#bonuses {
            font-family: monospace;
        }
    </style>
@endpush
