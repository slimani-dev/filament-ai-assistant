<script data-navigate-once>
    window.slimaniAssistant = ($wire) => ({
        open: localStorage.getItem('sla-open') === '1',
        reading: true,
        busy: false,
        mouse: null,
        moved: 0,
        drawing: false,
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
            const next = this.then;
            this.then = null;
            if (next) await next();
            await this.look();
        },

        // The dots near the mouse swell into squares that almost touch. They follow it late and shrink back slowly.
        light(event) {
            if (event.pointerType !== 'mouse' || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
            const box = this.$refs.dots.getBoundingClientRect();
            this.moved = performance.now();
            this.mouse = { x: event.clientX - box.left, y: event.clientY - box.top };
            if (this.drawing) return;
            this.drawing = true;
            const canvas = this.$refs.dots, pen = canvas.getContext('2d'), cell = 14, reach = 84, sizes = new Map();
            const at = { ...this.mouse };
            let before = performance.now();
            const draw = (now) => {
                // The same speed on every screen, whatever its refresh rate.
                const time = Math.min(50, now - before), ease = (ms) => 1 - Math.exp(-time / ms);
                before = now;
                const ratio = window.devicePixelRatio || 1, width = canvas.clientWidth, height = canvas.clientHeight;
                if (canvas.width !== Math.round(width * ratio) || canvas.height !== Math.round(height * ratio)) {
                    canvas.width = Math.round(width * ratio);
                    canvas.height = Math.round(height * ratio);
                }
                pen.setTransform(ratio, 0, 0, ratio, 0, 0);
                pen.clearRect(0, 0, width, height);
                pen.fillStyle = getComputedStyle(canvas).color;
                // At rest they fade away, until the mouse moves again.
                if (now - this.moved > 2500) this.mouse = null;
                if (this.mouse) {
                    at.x += (this.mouse.x - at.x) * ease(160);
                    at.y += (this.mouse.y - at.y) * ease(160);
                    for (let column = Math.floor((at.x - reach) / cell); column <= (at.x + reach) / cell; column++) {
                        for (let row = Math.floor((at.y - reach) / cell); row <= (at.y + reach) / cell; row++) {
                            const key = `${column},${row}`;
                            if (! sizes.has(key)) sizes.set(key, { column, row, size: 0 });
                        }
                    }
                }
                for (const [key, dot] of sizes) {
                    const x = (dot.column + .5) * cell, y = (dot.row + .5) * cell;
                    const near = this.mouse ? Math.max(0, 1 - Math.hypot(x - at.x, y - at.y) / reach) : 0;
                    const goal = near * near * (3 - 2 * near);
                    dot.size += (goal - dot.size) * ease(goal > dot.size ? 110 : 420);
                    if (dot.size < .01 && goal < .01) {
                        sizes.delete(key);
                        continue;
                    }
                    const side = 2 + dot.size * 10.5;
                    pen.globalAlpha = Math.min(1, dot.size * 4) * (.6 - dot.size * .25);
                    pen.beginPath();
                    pen.roundRect(x - side / 2, y - side / 2, side, side, Math.max(1, 2.5 * (1 - dot.size) + 1));
                    pen.fill();
                }
                if (sizes.size) return requestAnimationFrame(draw);
                this.drawing = false;
            };
            requestAnimationFrame(draw);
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
                await $wire.ask(text, ...await this.state(), location.href);
            } finally {
                this.busy = false;
                this.sent = '';
            }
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
            if (action.type === 'open') this.go(action);
            if (action.type === 'fill') for (const field of action.fields) await this.set(field.path, field.value);
            if (action.type === 'submit') await this.submit(action);
        },
        go(action) {
            this.wide = false;
            if (action.fill.length) this.then = async () => {
                const [snapshot] = await this.state(true);
                for (const step of await $wire.fillOpened(action.fill, snapshot, location.href)) await this.run(step);
            };
            Livewire.navigate(action.url);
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
                .filter((el, i, all) => el && all.indexOf(el) === i).map((el) => Livewire.find(el.getAttribute('wire:id')).$refresh()));
        },
    });
</script>
