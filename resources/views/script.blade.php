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
        async state(always = false) {
            const page = this.reading || always ? this.page() : null;
            if (! page) return [null, [], []];
            // Send what was typed but not synced yet, so the server sees the form as it is now.
            if (JSON.stringify(page.__instance.ephemeral) !== JSON.stringify(page.__instance.canonical)) await page.$commit();
            // The charts, figures and tables inside the page.
            const around = [...document.querySelectorAll('.fi-page [wire\\:id]')].map((el) => Livewire.find(el.getAttribute('wire:id'))?.__instance)
                .filter((part) => part && part.id !== page.__instance.id).slice(0, 15).map((part) => part.snapshotEncoded);
            return [page.__instance.snapshotEncoded, this.selected(), around];
        },
        async look() {
            if (! this.open) return;
            this.context = await $wire.look(...(await this.state()).slice(0, 2));
        },
        lookSoon() { clearTimeout(this.timer); this.timer = setTimeout(() => this.busy || this.look(), 400); },
        async arrived() {
            this.show();
            this.here = location.href;
            this.clean = this.values(this.page());
            const next = this.then;
            this.then = null;
            if (next) await next();
            await this.look();
        },

        // The dots near the mouse light up.
        light(event) {
            if (event.pointerType !== 'mouse') return;
            const panel = event.currentTarget, box = panel.getBoundingClientRect();
            // The dots start under the header.
            panel.style.setProperty('--sla-mouse-x', `${event.clientX - box.left}px`);
            panel.style.setProperty('--sla-mouse-y', `${event.clientY - box.top - panel.firstElementChild.offsetHeight}px`);
            panel.classList.add('sla-lit');
        },

        // --- Messages ----------------------------------------------------------------------
        async send(text) {
            text = (text ?? '').trim();
            if (! text || this.busy) return;
            this.busy = true;
            this.sent = text;
            this.draft = '';
            this.$nextTick(() => { this.$refs.prompt.style.height = 'auto'; this.down(); });
            try {
                const [snapshot, selected, around] = await this.state();
                await $wire.ask(text, snapshot, selected, location.href, around);
            } finally {
                this.busy = false;
                this.sent = '';
            }
        },
        // In the middle of an answer: do it, then show the assistant how the page looks now.
        async act({ token, id, actions }) {
            for (const action of actions) await this.run(action);
            const [snapshot, selected, around] = await this.state();
            await $wire.acted(token, id, snapshot, selected, location.href, around);
        },
        async answered(actions) {
            for (const action of actions ?? []) await this.run(action);
            // It may have changed what the page shows.
            if (! actions?.length) await this.refresh();
        },

        // --- What the assistant may do to the page -----------------------------------------
        async run(action) {
            if (action.path && action.path !== location.pathname) {
                new FilamentNotification().title(@js(__('You left the page this was for'))).body(@js(__('Nothing was changed. Ask me again there.'))).warning().send();
                return;
            }
            // On a phone the panel covers the page: step aside to show the result.
            if (window.innerWidth < 1024 && this.open) this.toggle();
            if (action.type === 'open') await this.go(action);
            if (action.type === 'set') await this.change(action);
            if (action.type === 'fill') for (const field of action.fields) await this.set(field.path, field.value);
            if (action.type === 'submit') await this.submit(action);
        },
        async go(action) {
            this.wide = false;
            if (this.elsewhere(action.url)) {
                await new Promise((arrived) => {
                    this.then = arrived;
                    setTimeout(arrived, 8000);
                    Livewire.navigate(action.url);
                });
                // Charts and tables that load after the page.
                await new Promise((done) => setTimeout(done, 500));
            }
            if (! action.fill.length) return;
            const [snapshot] = await this.state(true);
            for (const step of await $wire.fillOpened(action.fill, snapshot, location.href)) await this.run(step);
        },
        // A filter, a search, an order, a tab or a period.
        async change(action) {
            const part = Livewire.find(action.component);
            if (! part) return;
            await part.$set(action.key, action.value);
            if (action.call) await part[action.call]();
            // A tab brings another table with it.
            await new Promise((done) => setTimeout(done, 400));
            // The section below a record is in the page itself: show its table.
            const el = action.key === 'activeRelationManager'
                ? [...document.querySelectorAll('.fi-page [wire\\:id]')].pop()
                : document.querySelector(`[wire\\:id="${action.component}"]`);
            if (! el || el.querySelector('.fi-page')) return;
            const waiting = () => Livewire.find(el.getAttribute('wire:id'))?.__instance.snapshot.memo.lazyLoaded === false;
            const loads = waiting();
            el.scrollIntoView({ block: 'nearest', behavior: loads ? 'instant' : 'smooth' });
            // It loads when it comes into view, and pictures above it can still push it down.
            for (let i = 0; i < 20 && waiting(); i++) {
                await new Promise((done) => setTimeout(done, 200));
                el.scrollIntoView({ block: 'nearest', behavior: 'instant' });
            }
            if (loads) el.scrollIntoView({ block: 'center', behavior: 'instant' });
            el.classList.add('sla-filled');
            setTimeout(() => el.classList.remove('sla-filled'), 2200);
        },
        async submit(action) {
            const page = this.page(), from = location.href;
            const saved = async () => { const [snapshot] = await this.state(true); await $wire.saved(snapshot); };
            this.then = saved;
            await page[action.method]();
            // Creating moves to the new record, and arrived() goes on from there. Editing stays here.
            await new Promise((done) => setTimeout(done, 600));
            if (location.href !== from || ! this.then) return;
            this.then = null;
            const wrong = document.querySelector('.fi-page .fi-fo-field-wrp-error-message');
            if (wrong) return wrong.scrollIntoView({ block: 'center', behavior: 'smooth' });
            this.clean = this.values(page);
            await saved();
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
        async refresh() {
            const page = this.page();
            // Never over something typed and not saved.
            if (page && this.clean !== 'null' && this.values(page) !== this.clean) return;
            await Promise.all([...document.querySelectorAll('.fi-page')].flatMap((el) => [el.closest('[wire\\:id]'), ...el.querySelectorAll('[wire\\:id]')])
                .filter((el, i, all) => el && all.indexOf(el) === i).map((el) => Livewire.find(el.getAttribute('wire:id')))
                // What is further down and not loaded yet will be fresh anyway.
                .filter((part) => part && part.__instance.snapshot.memo.lazyLoaded !== false).map((part) => part.$refresh()));
        },
    });
</script>
