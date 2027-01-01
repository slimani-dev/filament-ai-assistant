<form class="sla-setup" wire:submit="save">
    {{ $this->form }}
    {{-- Until Start is pressed in Telegram. --}}
    @if ($waiting)
        <span wire:poll.4s hidden></span>
    @endif
    <footer>
        <x-filament::button type="submit" wire:target="save">{{ __('Save') }}</x-filament::button>
    </footer>
    <x-filament-actions::modals />
</form>
