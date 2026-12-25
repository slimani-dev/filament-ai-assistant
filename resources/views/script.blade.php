<script data-navigate-once>
    window.slimaniAssistant = ($wire) => ({
        open: localStorage.getItem('sla-open') === '1',
        reading: true,
        busy: false,
        menu: false,
        wide: false,
        sent: '',
        draft: '',
        then: null,
        here: location.href,
        clean: null,
        context: { title: null, detail: null, suggestions: [] },

        init() {
            this.show();
            this.arrived();
            new MutationObserver(() => this.down()).observe(this.$refs.body, { childList: true, subtree: true });
            // Ticking rows, filtering or searching changes what is being looked at.
            Livewire.hook('commit', ({ component, succeed }) => succeed(() => {
                if (component.id === this.page()?.__instance.id) this.lookSoon();
            }));
            document.addEventListener('change', (event) => { if (event.target.closest?.('.fi-ta')) this.lookSoon(); });
        },
        toggle() { this.open = ! this.open; this.show(); if (this.open) this.look(); },
        show() {
            localStorage.setItem('sla-open', this.open ? '1' : '0');
            document.documentElement.classList.toggle('sla-docked', this.open);
            this.$nextTick(() => { this.down(); if (this.open && window.innerWidth >= 1024) this.$refs.prompt?.focus(); });
        },
        // Keep the last question in view, so a long answer is read from its start.
        elsewhere(url) { const a = new URL(url, location), b = new URL(this.here); return a.pathname !== b.pathname; },
        down() {
            const body = this.$refs.body;
            if (! body) return;
            const asked = [...body.querySelectorAll('.sla-user')].filter((el) => el.offsetParent).pop();
            body.scrollTop = asked ? asked.offsetTop - 16 : body.scrollHeight;
        },

        // --- The page beside the chat ------------------------------------------------------
        page() {
            const id = document.querySelector('.fi-page')?.closest('[wire\\:id]')?.getAttribute('wire:id');
            return id ? Livewire.find(id) : null;
        },
        values(page) { return JSON.stringify(page?.__instance.ephemeral.data ?? null); },
        selected() { return [...document.querySelectorAll('.fi-page .fi-ta-record-checkbox:checked')].map((box) => box.value); },
        async state() {
            const page = this.reading ? this.page() : null;
            if (! page) return [null, []];
            // Send what was typed but not synced yet, so the server sees the form as it is now.
            if (JSON.stringify(page.__instance.ephemeral) !== JSON.stringify(page.__instance.canonical)) await page.$commit();
            return [page.__instance.snapshotEncoded, this.selected()];
        },
        async look() {
            if (! this.open) return;
            this.context = await $wire.look(...await this.state());
        },
        lookSoon() { clearTimeout(this.timer); this.timer = setTimeout(() => this.busy || this.look(), 400); },
        async arrived() {
            this.show();
            this.here = location.href;
            this.clean = this.values(this.page());
            await this.look();
            const then = this.then;
            this.then = null;
            // A fast page can arrive before the message that opened it is finished.
            while (then && this.busy) await new Promise((done) => setTimeout(done, 50));
            if (then) await this.send(then, true);
        },

        // --- Messages ----------------------------------------------------------------------
        async send(text, quiet = false) {
            text = (text ?? '').trim();
            if (! text || this.busy) return;
            this.busy = true;
            this.sent = quiet ? '' : text;
            if (! quiet) this.draft = '';
            this.$nextTick(() => { this.$refs.prompt.style.height = 'auto'; this.down(); });
            try {
                const actions = await $wire.ask(text, ...await this.state(), quiet);
                for (const action of actions ?? []) await this.run(action);
            } finally {
                this.busy = false;
                this.sent = '';
                this.lookSoon();
            }
        },

        // --- What the assistant may do to the page -----------------------------------------
        async run(action) {
            if (action.type === 'open') { this.wide = false; this.then = action.then; Livewire.navigate(action.url); }
            // On a phone the panel covers the page: step aside to show the result.
            if (['open', 'fill', 'submit'].includes(action.type) && ! action.then && window.innerWidth < 1024 && this.open) this.toggle();
            if (action.type === 'fill') for (const field of action.fields) await this.set(field.path, field.value);
            if (action.type === 'submit') await this.submit(action);
            if (action.type === 'refresh') await this.refresh();
        },
        async submit(action) {
            const page = this.page(), from = location.href;
            this.then = action.then;
            await page[action.method]();
            // Creating moves to the new record, and arrived() goes on from there. Editing stays here.
            await new Promise((done) => setTimeout(done, 600));
            if (location.href !== from || ! this.then) return;
            this.then = null;
            const wrong = document.querySelector('.fi-page .fi-fo-field-wrp-error-message');
            if (wrong) return wrong.scrollIntoView({ block: 'center', behavior: 'smooth' });
            this.clean = this.values(page);
            setTimeout(() => this.send(action.then, true), 50);
        },
        async set(path, value) {
            await this.page().$set(path, value);
            const id = path.replace(/^data\./, 'form.');
            const field = (document.getElementById(id) ?? document.querySelector(`[id^="${CSS.escape(id)}"]`))?.closest('.fi-fo-field');
            if (! field) return;
            field.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            field.classList.add('sla-filled');
            setTimeout(() => field.classList.remove('sla-filled'), 2200);
        },
        // Accept or undo one correction, only when the text is still the one that was checked.
        async put(path, from, to) {
            const page = this.page();
            if (! page || (page.$get(path) ?? '') !== from) {
                new FilamentNotification().title(@js(__('This text changed since I checked it'))).body(@js(__('Ask me to proofread again.'))).warning().send();
                return false;
            }
            await this.set(path, to);
            return true;
        },
        async refresh(quiet = false) {
            const page = this.page();
            if (page && this.clean !== 'null' && this.values(page) !== this.clean) {
                if (quiet) return;
                new FilamentNotification().title(@js(__('Your unsaved changes were kept'))).body(@js(__('Save or reload the page to see the latest version.'))).warning().send();
                return;
            }
            await Promise.all([...document.querySelectorAll('.fi-page')].flatMap((el) => [el.closest('[wire\\:id]'), ...el.querySelectorAll('[wire\\:id]')])
                .filter((el, i, all) => el && all.indexOf(el) === i).map((el) => Livewire.find(el.getAttribute('wire:id')).$refresh()));
        },
    });
</script>
