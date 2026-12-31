{{-- In the head, before anything is painted: an open chat is already there when a page loads. --}}
<script>
    (() => {
        const width = Number(localStorage.getItem('sla-width')), root = document.documentElement;
        if (localStorage.getItem('sla-open') !== '1') return;
        root.classList.add('sla-docked');
        if (width) root.style.setProperty('--sla-width', `min(${width}px, max(320px, 100vw - 480px))`);
    })();
</script>
