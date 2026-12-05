@if ($selectedDominion->round->discord_guild_id && $selectedDominion->realm->number != 0 && $selectedDominion->realm->getSetting('usediscord') !== false)
    <div class="card">
        <div class="card-header">
            <span class="card-title">Team Play</span>
        </div>
        <div class="card-body text-justify">
            <p>Open Dominion is intended to be played as a team game. For the best social team play experience, join us on Discord. There is a helpful community of players, particularly your realmies, who can teach and guide you.</p>
            <div class="text-center">
                <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#joinDiscordModal">
                    <i class="ra ra-speech-bubbles"></i> Join Realm Discord
                </button>
            </div>
        </div>
    </div>

    @once
        <div class="modal fade" id="joinDiscordModal" tabindex="-1" aria-labelledby="joinDiscordModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="joinDiscordModalLabel">Before you join</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p><b>The recent issues with Discord's API have been resolved!</b> Users can no longer see the names or permissions of channels they are not a member of themselves.</p>
                        <p>Each round, there is <i>one</i> Discord server that is shared between all realms. Your realm's channels are visible only to members of your own realm. Everyone in your realm can see that you've joined the server and anything you post in your realm's channels, even after you leave the server.</p>
                        <p class="mb-0">You are welcome to create your own Discord server and share the invite with your realmies in the <a href="{{ route('dominion.council') }}">Council</a>.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-dark" data-bs-dismiss="modal">Cancel</button>
                        <a href="{{ $discordHelper->getDiscordConnectUrl('join') }}" target="_blank" class="btn btn-primary">
                            <i class="ra ra-speech-bubbles"></i> Continue to Discord
                        </a>
                    </div>
                </div>
            </div>
        </div>
    @endonce
@endif
