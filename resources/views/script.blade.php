<script data-navigate-once>
    // A window of Filament keeps the focus inside itself. The chat stands beside it, so it may be written in all the same.
    window.filamentAiAssistantFocus ??= (() => {
        const beside = (event) => {
            const windows = [...document.querySelectorAll('.fi-modal.fi-modal-open')];
            return event.target.closest?.('.sla') && windows.length > 0 && ! windows.some((el) => el.closest('.sla'));
        };
        window.addEventListener('focusin', (event) => { if (beside(event)) event.stopImmediatePropagation(); }, true);
        window.addEventListener('keydown', (event) => {
            if (! ['Tab', 'Escape'].includes(event.key) || ! beside(event)) return;
            event.stopImmediatePropagation();
            // Escape leaves the chat first; the window and what was typed in it stay.
            if (event.key === 'Escape') event.target.blur();
        }, true);
        return true;
    })();

    window.filamentAiAssistant = ($wire) => ({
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
        // In this tab, for this user: a page that loads in full does not lose what was being typed.
        kept: @js('sla-draft-'.\Filament\Facades\Filament::auth()->id()),
        then: null,
        here: location.href,
        clean: {},
        seen: null,
        context: { title: null, detail: null, suggestions: [] },

        init() {
            this.draft = sessionStorage.getItem(this.kept) ?? '';
            this.$watch('draft', (draft) => draft ? sessionStorage.setItem(this.kept, draft) : sessionStorage.removeItem(this.kept));
            this.$nextTick(() => { if (this.draft) this.$refs.prompt.style.height = Math.min(this.$refs.prompt.scrollHeight, 160) + 'px'; });
            this.show();
            this.arrived();
            new MutationObserver(() => this.down()).observe(this.$refs.body, { childList: true, subtree: true });
            // Ticking rows, filtering or searching changes what is being looked at.
            Livewire.hook('commit', ({ component, succeed }) => succeed(() => {
                if (component.id !== $wire.__instance.id && (component.id === this.page()?.__instance.id || component.ephemeral.mountedActions?.length)) this.lookSoon();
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
        resets(seconds) {
            const [value, unit] = seconds < 60 ? [seconds, 'second'] : seconds < 3600 ? [seconds / 60, 'minute'] : [seconds / 3600, 'hour'];
            return @js(__('resets in :time')).replace(':time', new Intl.NumberFormat(document.documentElement.lang || undefined, { style: 'unit', unit, unitDisplay: 'short' }).format(Math.ceil(value)));
        },
        toggle() { this.open = ! this.open; this.show(); if (this.open) this.look(); },
        show() {
            localStorage.setItem('sla-open', this.open ? '1' : '0');
            this.dock();
            this.$nextTick(() => { this.down(); if (this.open && window.innerWidth >= 1024) this.$refs.prompt?.focus(); });
        },
        dock() {
            document.documentElement.classList.toggle('sla-docked', this.open);
            this.fit();
        },
        // Livewire gives <html> the attributes of the next page, and moving the chat into it loses its scroll and focus.
        // All of it is put back before anything is painted, so the chat does not seem to move.
        leaving(event) {
            const { body, prompt } = this.$refs, top = body.scrollTop, writing = document.activeElement === prompt && [prompt.selectionStart, prompt.selectionEnd];
            event.detail.onSwap?.(() => {
                if (! this.$root.isConnected) return;
                this.dock();
                body.scrollTop = top;
                if (writing) { prompt.focus({ preventScroll: true }); prompt.setSelectionRange(...writing); }
            });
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
            // The window or slide-over on top, when it has a form; else the page itself.
            const over = [...document.querySelectorAll('.fi-modal.fi-modal-open')].filter((el) => ! el.closest('.sla')).reverse()
                .map((el) => this.owner(el)).find((part) => part && this.root(part) !== 'data' && Object.keys(part.$get(this.root(part)) ?? {}).length);
            return over ?? this.owner(document.querySelector('.fi-page'));
        },
        owner(el) {
            while (el) {
                const found = el.closest('[wire\\:id]');
                if (found) return Livewire.find(found.getAttribute('wire:id')) ?? null;
                while (el && ! el._x_teleportBack) el = el.parentElement;
                el = el?._x_teleportBack;
            }
            return null;
        },
        // Where the values of the form in front are kept.
        root(page) {
            const open = page?.__instance.ephemeral.mountedActions?.length;
            return open ? `mountedActions.${open - 1}.data` : 'data';
        },
        values(page) { return JSON.stringify(page?.$get(this.root(page)) ?? null); },
        // Which form it is: a window for another record is another form.
        form(page) {
            return page && [page.__instance.id, this.root(page), JSON.stringify((page.__instance.ephemeral.mountedActions ?? []).map(({ name, arguments: given, context }) => [name, given, context]))].join('|');
        },
        // The form as it was when it opened.
        opened(page) { return JSON.parse(this.clean[this.form(page)] ?? 'null'); },
        watch() {
            const page = this.page(), key = this.form(page);
            if (! page) return;
            // A closed window begins anew the next time.
            if (this.root(page) === 'data') this.clean = Object.fromEntries(Object.entries(this.clean).filter(([form]) => form.split('|')[1] === 'data'));
            this.clean[key] ??= this.values(page);
        },
        // The form as the assistant last read it, to tell what was typed since.
        remember() {
            const page = this.page();
            this.seen = page ? { form: this.form(page), root: this.root(page), data: JSON.parse(this.values(page)) } : null;
        },
        // PHP writes an empty object as a list.
        same(a, b) { const text = (value) => JSON.stringify(value ?? null).replaceAll('{}', '[]'); return text(a) === text(b); },
        inside(path, root) { return path.slice(root.length + 1).split('.'); },
        at(data, path, root) { return this.inside(path, root).reduce((value, key) => value?.[key], data); },
        // What differs between two states of a form: the path and the old value. Lists and rich texts count as one value.
        differences(old, now, path) {
            const deep = (value) => value && typeof value === 'object' && ! Array.isArray(value) && value.type !== 'doc';
            if (this.same(old, now)) return [];
            if (! deep(old ?? {}) || ! deep(now)) return [{ path, old: old ?? null }];
            return [...new Set([...Object.keys(old ?? {}), ...Object.keys(now)])].flatMap((key) => this.differences(old?.[key], now[key], `${path}.${key}`));
        },
        // What was changed and not saved, with what it said before.
        unsaved() {
            const page = this.reading ? this.page() : null, clean = page && this.opened(page);
            if (! page || ! clean) return null;
            const short = (old) => typeof old === 'string' ? old.slice(0, 20000) : (JSON.stringify(old)?.length > 50000 ? null : old);
            return JSON.stringify(Object.fromEntries(this.differences(clean, JSON.parse(this.values(page)), this.root(page)).slice(0, 60).map(({ path, old }) => [path, short(old)])));
        },
        selected() { return [...document.querySelectorAll('.fi-page .fi-ta-record-checkbox:checked')].map((box) => box.value); },
        async state(always = false) {
            const page = this.reading || always ? this.page() : null;
            if (! page) return [null, [], []];
            this.watch();
            // Send what was typed but not synced yet, so the server sees the form as it is now.
            if (JSON.stringify(page.__instance.ephemeral) !== JSON.stringify(page.__instance.canonical)) await page.$commit();
            // The charts, figures and tables inside the page.
            const around = [...document.querySelectorAll('.fi-page [wire\\:id]')].map((el) => Livewire.find(el.getAttribute('wire:id'))?.__instance)
                .filter((part) => part && part.id !== page.__instance.id).slice(0, 15).map((part) => part.snapshotEncoded);
            return [page.__instance.snapshotEncoded, this.selected(), around];
        },
        async look() {
            this.watch();
            if (! this.open) return;
            this.context = await $wire.look(...(await this.state()).slice(0, 2));
        },
        lookSoon() { clearTimeout(this.timer); this.timer = setTimeout(() => this.busy || this.look(), 400); },
        async arrived() {
            this.dock();
            this.here = location.href;
            this.clean = {};
            this.watch();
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
        // A suggestion is sent beside the draft: what was being typed stays.
        async send(text, draft = '') {
            text = (text ?? '').trim();
            if (! (text || this.files.length) || this.busy) return;
            const files = [...this.files];
            this.busy = true;
            this.sent = text || files.map((file) => file.name).join(', ');
            this.draft = draft;
            this.files = [];
            this.$nextTick(() => { if (! draft) this.$refs.prompt.style.height = 'auto'; this.down(); });
            try {
                if (files.length) await new Promise((done, failed) => $wire.uploadMultiple('files', files.map((file) => Alpine.raw(file.file)), done, failed));
                const [snapshot, selected, around] = await this.state();
                this.remember();
                await $wire.ask(text, snapshot, selected, location.href, around, files.map((file) => file.preview), this.unsaved());
            } catch (error) {
                // Nothing typed or attached is lost.
                [this.draft, this.files] = [draft || text, files];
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
                this.files.push({ key: crypto.randomUUID?.() ?? Math.random(), name: send.name, type: send.type, file: send, preview: url && url.length < 60000 ? url : null });
            }
            this.$refs.prompt.focus();
            if (this.known()) await this.send('');
        },
        // This page always does the same with such files, and says they can go without a word.
        known() {
            const takes = (item, type) => item.files.some((wanted) => wanted === type || (wanted.endsWith('/*') && type.startsWith(wanted.slice(0, -1))));
            return this.reading && this.files.length && ! this.draft.trim() && ! this.$root.querySelector('.sla-quick')?.disabled
                && this.context.suggestions.some((item) => item.auto_send && item.files?.length && this.files.every((file) => takes(item, file.type)));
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
            // Only looking again, and the page is no longer there: what was read before stays.
            if (actions.some((action) => action.type === 'look' && action.path && action.path !== location.pathname)) return;
            for (const action of actions.filter((action) => action.type !== 'look')) await this.run(action);
            const [snapshot, selected, around] = await this.state();
            this.remember();
            await $wire.acted(token, id, snapshot, selected, location.href, around, this.unsaved());
        },
        async answered(actions) {
            for (const action of actions ?? []) await this.run(action);
            // It may have changed what the page shows.
            if (! actions?.length) await this.refresh();
        },

        // --- What the assistant may do to the page -----------------------------------------
        left() {
            new FilamentNotification().title(@js(__('You left the page this was for'))).body(@js(__('Nothing was changed. Ask me again there.'))).warning().send();
            return false;
        },
        async run(action) {
            if (action.path && action.path !== location.pathname) return this.left();
            // On a phone the panel covers the page: step aside to show the result.
            if (window.innerWidth < 1024 && this.open) this.toggle();
            if (action.type === 'open') await this.go(action);
            if (action.type === 'set') await this.change(action);
            if (action.type === 'fill') await this.fill(action.fields);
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
            this.remember();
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
            const wrong = [...document.querySelectorAll('.fi-page .fi-fo-field-wrp-error-message, .fi-modal-open .fi-fo-field-wrp-error-message')].find((el) => el.offsetParent);
            if (wrong) return wrong.scrollIntoView({ block: 'center', behavior: 'smooth' });
            if (page.__instance.id === this.page()?.__instance.id) this.clean[this.form(page)] = this.values(page);
            await saved();
        },
        // Never over something typed since the assistant read the form: that field gets a proposal instead.
        async fill(fields) {
            const page = this.page(), root = this.root(page);
            if (! page) return;
            // The window it was for was closed, or another one is open.
            if (fields.some(({ path }) => ! path.startsWith(`${root}.`)) || (root !== 'data' && this.seen && this.seen.form !== this.form(page))) return this.left();
            const read = this.seen?.form === this.form(page) ? this.seen.data : this.opened(page);
            const kept = fields.filter(({ path, value }) => read && ! this.same(this.at(read, path, root), page.$get(path)) && ! this.same(value, page.$get(path)));
            for (const field of fields) if (! kept.includes(field)) await this.set(field.path, field.value);
            if (! kept.length) return;
            const [snapshot] = await this.state(true);
            await $wire.kept(kept.map(({ path, value }) => ({ path, value })), snapshot, location.href);
        },
        async set(path, value) {
            const page = this.page(), root = this.root(page), before = JSON.parse(this.values(page));
            await page.$set(path, value);
            // A rich editor puts the text in its own form first.
            if (value && typeof value === 'object') await new Promise((done) => setTimeout(done, 300));
            // This one and the fields it changed are known, what was typed elsewhere is not.
            const after = JSON.parse(this.values(page));
            if (this.seen?.data && this.seen.form === this.form(page)) for (const change of this.differences(before, after, root)) {
                const keys = this.inside(change.path, root), last = keys.pop();
                const into = keys.reduce((data, key) => data?.[key], this.seen.data);
                if (into && typeof into === 'object') into[last] = this.at(after, change.path, root);
            }
            const id = (root === 'data' ? 'form' : `mountedActionSchema${root.split('.')[1]}`) + path.slice(root.length);
            const field = (document.getElementById(id) ?? document.querySelector(`[id^="${CSS.escape(id)}"]`))?.closest('.fi-fo-field');
            if (! field) return;
            field.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            field.classList.add('sla-filled');
            setTimeout(() => field.classList.remove('sla-filled'), 2200);
        },
        // Accept or undo one correction, only when the text is still the one that was checked.
        async put(change, undo = false) {
            const { path } = change, from = undo ? change.new : change.old, to = undo ? change.old : change.new;
            const page = this.page();
            if (page && ! path.startsWith(`${this.root(page)}.`)) return this.left();
            if (! page || ! this.same(page.$get(path) || '', from || '')) {
                new FilamentNotification().title(@js(__('This text changed since I checked it'))).body(@js(__('Ask me to proofread again.'))).warning().send();
                return false;
            }
            await this.set(path, to);
            change[undo ? 'old' : 'new'] = JSON.parse(JSON.stringify(page.$get(path) ?? ''));
            return true;
        },
        async refresh() {
            const page = this.page();
            // Never over something typed and not saved.
            if (page && this.opened(page) && ! this.same(JSON.parse(this.values(page)), this.opened(page))) return;
            await Promise.all([...document.querySelectorAll('.fi-page')].flatMap((el) => [el.closest('[wire\\:id]'), ...el.querySelectorAll('[wire\\:id]')])
                .filter((el, i, all) => el && all.indexOf(el) === i).map((el) => Livewire.find(el.getAttribute('wire:id')))
                // What is further down and not loaded yet will be fresh anyway.
                .filter((part) => part && part.__instance.snapshot.memo.lazyLoaded !== false).map((part) => part.$refresh()));
        },
    });
</script>
