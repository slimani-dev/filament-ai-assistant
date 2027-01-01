<form class="sla-setup" wire:submit="save">
    {{ $this->form }}
    <footer>
        <x-filament::button type="submit" wire:target="save">{{ __('Save') }}</x-filament::button>
    </footer>
    <x-filament-actions::modals />
</form>
