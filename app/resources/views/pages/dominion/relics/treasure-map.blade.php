@extends ('layouts.master')

@section('page-header', $relicHelper->getName(true))

@section('content')
    <div class="row">
        <div class="col-sm-12 col-md-9">
            <div class="alert d-none" role="status" data-tm-result>
                <strong data-tm-result-title></strong> <span data-tm-result-text></span>
            </div>

            <div class="card card-primary mb-3 d-none" data-tm-outcome>
                <div class="card-header">
                    <span class="card-title" data-tm-outcome-title></span>
                </div>
                <div class="card-body table-responsive">
                    <table class="table table-sm mb-0 d-none" data-tm-rewards-table>
                        <tbody data-tm-rewards></tbody>
                    </table>
                    <p class="text-muted mb-0 d-none" data-tm-outcome-empty>The crew came home empty-handed.</p>
                </div>
                <div class="card-footer text-end">
                    <a href="{{ route('dominion.relics') }}" class="btn btn-sm btn-primary">Back to {{ $relicHelper->getName(true) }}</a>
                </div>
            </div>

            <div class="card card-primary treasure-map" id="treasure-map">
                <div class="card-header d-flex flex-wrap align-items-center gap-2">
                    <span class="card-title">
                        <i class="ra ra-scroll-unfurled"></i> {{ $map->name }}
                        <small class="{{ $relicHelper->getRarityClass($map->rarity) }}">{{ $relicHelper->getRarityLabel($map->rarity) }}</small>
                    </span>
                    <span class="ms-auto treasure-map-supplies" data-tm-supplies>
                        <span class="text-muted">Supplies</span>
                        <strong data-tm-days></strong>
                        <span class="treasure-map-rations" data-tm-rations aria-hidden="true"></span>
                    </span>
                </div>
                <div class="card-body">
                    <p class="text-muted mb-3">
                        Ye've landed where the map says. These places look promisin'. Search wisely: every dig costs {{ $game['digCost'] }} {{ str_plural('day', $game['digCost']) }} o' supplies.
                    </p>

                    <div class="alert alert-danger alert-dismissible d-none" role="alert" data-tm-error>
                        <span data-tm-error-text></span>
                        <button type="button" class="btn-close" aria-label="Close" data-tm-error-close></button>
                    </div>

                    <div class="row g-3" data-tm-sites></div>
                </div>
            </div>

            <div class="card mt-3">
                <div class="card-header">
                    <span class="card-title"><i class="ra ra-quill-ink"></i> Captain's Log</span>
                </div>
                <div class="card-body">
                    <ol class="treasure-map-log mb-0" data-tm-log aria-live="polite"></ol>
                </div>
            </div>
        </div>

        <div class="col-sm-12 col-md-3">
            <div class="card">
                <div class="card-header">
                    <span class="card-title">How Treasure Maps Work</span>
                </div>
                <div class="card-body">
                    <p>Pick a place to dig. Each dig costs supplies, and when they run out the crew sails home and the map is lost.</p>
                    <p>An empty dig turns up a clue about where the treasure lies. One place hides a trap: it costs supplies and teaches ye nothin'.</p>
                    <p>Find the treasure to win two {{ strtolower($relicHelper->getName(true)) }} above the map's rarity, or better still on the first dig. They arrive even if your inventory is full.</p>
                    <p class="text-warning mb-0">Your first dig starts the expedition: from then on the map can't be listed or stolen.</p>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('inline-scripts')
    <script type="text/javascript">
        (function () {
            const game = @json($game);
            const root = document.getElementById('treasure-map');
            const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
            const logList = document.querySelector('[data-tm-log]');
            const sitesRow = root.querySelector('[data-tm-sites]');
            const errorBox = root.querySelector('[data-tm-error]');
            let busy = false;

            const stamps = {
                treasure: { text: 'Gold!', cls: 'text-bg-warning' },
                trap: { text: 'Trap', cls: 'text-bg-danger' },
                decoy: { text: 'Empty', cls: 'text-bg-secondary' },
            };
            const logClasses = {
                clue: 'text-info',
                trap: 'text-danger',
                lost: 'text-danger',
                treasure: 'text-warning fw-bold',
            };

            function el(tag, className, text) {
                const node = document.createElement(tag);
                if (className) {
                    node.className = className;
                }
                if (text !== undefined && text !== null) {
                    node.textContent = text;
                }
                return node;
            }

            function isOver() {
                return game.status === 'won' || game.status === 'lost';
            }

            function plural(count, word) {
                return count + ' ' + word + (count === 1 ? '' : 's');
            }

            function renderSupplies() {
                root.querySelector('[data-tm-days]').textContent = plural(game.days, 'day');
                const rations = root.querySelector('[data-tm-rations]');
                rations.replaceChildren();
                for (let i = 0; i < game.supplies; i++) {
                    rations.append(el('i', 'ra ra-meat' + (i >= game.days ? ' spent' : '')));
                }
            }

            function renderSites() {
                sitesRow.replaceChildren();
                game.sites.forEach(function (site, index) {
                    const col = el('div', 'col-sm-6 col-lg-4');
                    const card = el('div', 'card h-100 treasure-map-site' + (site.dug ? ' dug' : ''));
                    const body = el('div', 'card-body d-flex flex-column gap-2');
                    const title = el('h5', 'card-title mb-0', site.name);

                    if (site.role) {
                        const stamp = stamps[site.role];
                        body.append(el('span', 'badge treasure-map-stamp ' + stamp.cls, stamp.text));
                    }

                    const button = el('button', 'btn btn-sm w-100 mt-auto ' + (site.dug ? 'btn-outline-secondary' : 'btn-primary'));
                    button.type = 'button';
                    button.dataset.site = index;
                    button.disabled = site.dug || isOver() || busy;
                    button.innerHTML = site.dug
                        ? 'Dug'
                        : (isOver() ? '&mdash;' : '<i class="ra ra-shovel"></i> Dig here (&minus;' + plural(game.digCost, 'day') + ')');

                    body.append(title, el('p', 'card-text small text-muted mb-0', site.description), button);
                    card.append(body);
                    col.append(card);
                    sitesRow.append(col);
                });
            }

            function renderLog() {
                logList.replaceChildren();
                game.log.forEach(function (entry) {
                    const item = el('li', logClasses[entry.type] || '', entry.text);
                    if (entry.quote) {
                        item.append(' ', el('em', null, entry.quote));
                    }
                    logList.append(item);
                });
            }

            function renderResult() {
                const alertBox = document.querySelector('[data-tm-result]');
                const outcome = document.querySelector('[data-tm-outcome]');
                alertBox.classList.toggle('d-none', !isOver());
                outcome.classList.toggle('d-none', !isOver());
                if (!isOver()) {
                    return;
                }

                const won = game.status === 'won';
                const treasure = game.sites.find(function (site) { return site.role === 'treasure'; });
                alertBox.classList.remove('alert-success', 'alert-danger');
                alertBox.classList.add(won ? 'alert-success' : 'alert-danger');
                alertBox.querySelector('[data-tm-result-title]').textContent = won ? 'Treasure found!' : 'Marooned...';
                alertBox.querySelector('[data-tm-result-text]').textContent = won
                    ? 'Ye found it at ' + treasure.name + ' with ' + plural(game.days, 'day') + " o' supplies to spare."
                    : 'The gold was at ' + (treasure ? treasure.name : 'another place') + ' all along.';

                const title = outcome.querySelector('[data-tm-outcome-title]');
                title.replaceChildren(el('i', won ? 'ra ra-gold-bar' : 'ra ra-broken-skull'), ' ', won ? 'In the Chest' : 'Expedition Over');

                const rewards = outcome.querySelector('[data-tm-rewards]');
                rewards.replaceChildren();
                game.rewards.forEach(function (reward) {
                    const nameCell = el('td');
                    nameCell.append(el('strong', reward.rarityClass, reward.name), el('br'), el('small', 'text-muted', reward.rarity + ' \u00b7 ' + reward.category));
                    const row = el('tr');
                    row.append(nameCell);
                    rewards.append(row);
                });
                outcome.querySelector('[data-tm-rewards-table]').classList.toggle('d-none', game.rewards.length === 0);
                outcome.querySelector('[data-tm-outcome-empty]').classList.toggle('d-none', game.rewards.length > 0);
            }

            function render() {
                renderSupplies();
                renderSites();
                renderLog();
                renderResult();
            }

            function showError(message) {
                errorBox.querySelector('[data-tm-error-text]').textContent = message;
                errorBox.classList.remove('d-none');
            }

            function dig(site) {
                if (busy || isOver()) {
                    return;
                }
                busy = true;
                errorBox.classList.add('d-none');
                renderSites();

                fetch(game.digUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify({ site: site }),
                })
                    .then(function (response) {
                        return response.json().catch(function () { return {}; }).then(function (data) {
                            if (!response.ok) {
                                throw new Error(data.message || 'Something went wrong. Please try again.');
                            }
                            return data;
                        });
                    })
                    .then(function (data) {
                        game.days = data.days;
                        game.status = data.status;
                        game.sites = data.sites;
                        game.rewards = data.rewards;
                        game.log = game.log.concat(data.log);
                    })
                    .catch(function (error) {
                        showError(error.message);
                    })
                    .finally(function () {
                        busy = false;
                        render();
                    });
            }

            sitesRow.addEventListener('click', function (event) {
                const button = event.target.closest('button[data-site]');
                if (button && !button.disabled) {
                    dig(parseInt(button.dataset.site, 10));
                }
            });
            errorBox.querySelector('[data-tm-error-close]').addEventListener('click', function () {
                errorBox.classList.add('d-none');
            });

            render();
        })();
    </script>
@endpush
