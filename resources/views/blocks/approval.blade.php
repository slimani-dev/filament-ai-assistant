<div class="sla-card sla-approval">
    @include('filament-assistant::blocks.markdown', ['text' => $text])
    <footer>
        <button type="button" wire:click="decide(@js($token), true)" wire:loading.attr="disabled">Yes, do it</button>
        <button type="button" wire:click="decide(@js($token), false)" wire:loading.attr="disabled">No</button>
    </footer>
</div>
