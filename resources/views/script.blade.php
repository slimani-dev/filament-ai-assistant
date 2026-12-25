<script data-navigate-once>
    window.slimaniAssistant = ($wire) => ({
        open: localStorage.getItem('sla-open') === '1',
        reading: true,
        busy: false,
        files: [],
        dragging: false,
        menu: false,
        settings: false,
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
        // The edge of the panel: dragged, moved with the arrow keys, or double-clicked to put it back.
        width: Number(localStorage.getItem('sla-width')) || 0,
        resizing: false,
        least: 320,
        most() { return Math.max(this.least, document.documentElement.clientWidth - 480); },
        fit(width = this.width) {
            const root = document.documentElement;
            width ? root.style.setProperty('--sla-width', Math.round(Math.min(Math.max(width, this.least), this.most())) + 'px') : root.style.removeProperty('--sla-width');
        },
        resize(width) {
            this.width = width && Math.round(Math.min(Math.max(width, this.least), this.most()));
            this.width ? localStorage.setItem('sla-width', this.width) : localStorage.removeItem('sla-width');
            this.fit();
        },
        drag(event) {
            if (this.resizing) this.resize(document.documentElement.dir === 'rtl' ? event.clientX : document.documentElement.clientWidth - event.clientX);
        },
        nudge(by) { this.resize(this.$root.querySelector('.sla-panel').offsetWidth + (document.documentElement.dir === 'rtl' ? -by : by)); },
        toggle() { this.open = ! this.open; this.show(); if (this.open) this.look(); },
        show() {
            localStorage.setItem('sla-open', this.open ? '1' : '0');
            document.documentElement.classList.toggle('sla-docked', this.open);
            this.fit();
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
            if (! (text || this.files.length) || this.busy) return;
            const files = [...this.files];
            this.busy = true;
            this.sent = text || files.map((file) => file.name).join(', ');
            this.draft = '';
            this.files = [];
            this.$nextTick(() => { this.$refs.prompt.style.height = 'auto'; this.down(); });
            try {
                if (files.length) await new Promise((done, failed) => $wire.uploadMultiple('files', files.map((file) => Alpine.raw(file.file)), done, failed));
                const [snapshot, selected, around] = await this.state();
                await $wire.ask(text, snapshot, selected, location.href, around, files.map((file) => file.preview));
            } catch (error) {
                // Nothing typed or attached is lost.
                [this.draft, this.files] = [text, files];
                new FilamentNotification().title(@js(__('The message was not sent'))).body(@js(__('Check your connection or the size of the files, then send it again.'))).danger().send();
            } finally {
                this.busy = false;
                this.sent = '';
            }
        },
        paste(event) {
            const files = [...event.clipboardData.files], text = event.clipboardData.getData('text/plain').trim();
            // Cells copied from Excel or Word come with a picture of themselves: the text is what is meant.
            if (! files.length || (text && ! /^(file:|\/)/.test(text) && files.every((file) => file.type.startsWith('image/')))) return;
            event.preventDefault();
            this.attach(files);
        },
        async attach(list) {
            for (const file of [...list]) {
                if (this.files.length >= 5) {
                    new FilamentNotification().title(@js(__('Five files at most'))).warning().send();
                    break;
                }
                const small = await this.shrink(file, 2000, .9).catch(() => null), preview = await this.shrink(file, 240, .7).catch(() => null);
                const send = small && (file.size > 700000 || ! /png|jpeg|webp|gif/.test(file.type)) && small.size < file.size + 1 ? new File([small], file.name.replace(/\.\w+$/, '') + '.' + small.type.split('/')[1], { type: small.type }) : file;
                const url = preview && await new Promise((done) => { const reader = new FileReader(); reader.onload = () => done(reader.result); reader.readAsDataURL(preview); });
                this.files.push({ key: crypto.randomUUID?.() ?? Math.random(), name: send.name, file: send, preview: url && url.length < 60000 ? url : null });
            }
            this.$refs.prompt.focus();
        },
        // Screenshots of big screens are far larger than the assistant needs.
        async shrink(file, side, quality) {
            if (! file.type.startsWith('image/')) return null;
            const picture = await createImageBitmap(file), scale = Math.min(1, side / Math.max(picture.width, picture.height));
            const canvas = Object.assign(document.createElement('canvas'), { width: Math.max(1, Math.round(picture.width * scale)), height: Math.max(1, Math.round(picture.height * scale)) });
            canvas.getContext('2d').drawImage(picture, 0, 0, canvas.width, canvas.height);
            return new Promise((done) => canvas.toBlob(done, 'image/webp', quality));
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
            if (action.key === 'activeRelationManager' && action.value === '') return window.scrollTo({ top: 0, behavior: 'smooth' });
            const el = action.key === 'activeRelationManager'
                ? [...document.querySelectorAll('.fi-page [wire\\:id]')].pop() ?? document.querySelector('.fi-page .fi-sc-tabs')
                : document.querySelector(`[wire\\:id="${action.component}"]`);
            if (! el || el.querySelector('.fi-page')) return;
            const waiting = () => el.hasAttribute('wire:id') && Livewire.find(el.getAttribute('wire:id'))?.__instance.snapshot.memo.lazyLoaded === false;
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
