/*
 * The Book of Abstracts viewer (R4-32). One page at a time, drawn by the platform's own copy of Mozilla's pdf.js (/vendor/pdfjs/<version>/).
 * A module script, loaded only on the Book tab of a conference with an uploaded file. Without scripts or without module support the
 * page keeps the plain button "Open the PDF in a new tab". Any failure removes the viewer and shows the line that holds the same link.
 * Text from the PDF reaches the page only as text nodes (textContent), never as HTML.
 */
const box = document.getElementById('pdf');

if (box) {
    run(box).catch(() => fail());
}

function $(id) {
    return document.getElementById(id);
}

function fmt(text, values) {
    return String(text || '').replace(/:([niN])/g, (all, key) => (key in values ? String(values[key]) : all));
}

function fold(text) {
    return String(text || '').toLowerCase().normalize('NFKD').replace(/\p{M}/gu, '');
}

function words(query) {
    return fold(query).split(/[^\p{L}\p{N}]+/u).filter((word) => word.length >= 2);
}

let loadingTask = null;
let failed = false;

function fail() {
    if (failed) {
        return;
    }
    failed = true;
    try {
        if (loadingTask) {
            loadingTask.destroy();
        }
    } catch (e) {
        // already gone
    }
    const viewer = $('pdf');
    if (viewer) {
        viewer.remove();
    }
    const note = $('pdf-note');
    if (note) {
        note.hidden = true;
    }
    const line = $('pdf-failed');
    if (line) {
        line.hidden = false;
    }
}

async function run(root) {
    const d = root.dataset;
    const pagesEl = $('pdf-pages');
    const input = $('pdf-page');
    const search = $('pdf-q');
    const matchBtn = $('pdf-match');
    const prevBtn = $('pdf-prev');
    const nextBtn = $('pdf-next');
    const zoomEl = $('pdf-zoom');
    const hitsEl = $('pdf-hits');
    const rangeEl = $('pdf-range');
    const statusEl = $('pdf-status');
    const ZOOMS = [1, 1.25, 1.5, 2];

    root.hidden = false;
    const note = $('pdf-note');
    if (note) {
        note.hidden = false;
    }

    const pdfjs = await import(d.pdfjs);
    pdfjs.GlobalWorkerOptions.workerSrc = d.worker;
    loadingTask = pdfjs.getDocument({ url: d.src, isEvalSupported: false, enableXfa: false });
    const doc = await loadingTask.promise;
    const total = doc.numPages;

    $('pdf-total').textContent = String(total);
    input.max = String(total);
    pagesEl.setAttribute('aria-label', pagesEl.getAttribute('aria-label').replace(/[^ ,]+ pages\.$/, total + ' pages.'));

    const col = document.createElement('div');
    col.className = 'x-pdf-col';
    const pageBox = document.createElement('div');
    pageBox.className = 'x-pdf-page';
    pageBox.style.aspectRatio = '1 / 1.414';
    col.appendChild(pageBox);
    pagesEl.replaceChildren(col);

    let current = 1;
    let zoom = 0;
    let generation = 0;
    let renderTask = null;
    let textLayer = null;
    let lastPage = null;
    let lastWidth = pagesEl.clientWidth;
    let terms = [];
    let hits = [];
    let raw = [];
    let folded = [];
    let indexed = 0;
    let indexing = false;

    function cancelRender() {
        try {
            if (renderTask) {
                renderTask.cancel();
            }
            if (textLayer) {
                textLayer.cancel();
            }
        } catch (e) {
            // nothing left to cancel
        }
        renderTask = null;
        textLayer = null;
    }

    async function draw() {
        const mine = ++generation;
        cancelRender();
        if (lastPage) {
            lastPage.cleanup();
            lastPage = null;
        }
        try {
            const page = await doc.getPage(current);
            if (mine !== generation) {
                return;
            }
            lastPage = page;
            const base = page.getViewport({ scale: 1 });
            col.style.setProperty('--z', String(ZOOMS[zoom]));
            const cssWidth = pageBox.clientWidth || 600;
            const scale = cssWidth / base.width;
            const viewport = page.getViewport({ scale });
            let ratio = Math.min(window.devicePixelRatio || 1, 2);
            if (cssWidth * ratio > 2400) {
                ratio = 2400 / cssWidth;
            }
            const canvas = document.createElement('canvas');
            canvas.width = Math.floor(viewport.width * ratio);
            canvas.height = Math.floor(viewport.height * ratio);
            canvas.setAttribute('role', 'img');
            canvas.setAttribute('aria-label', fmt(d.canvas, { n: current }));
            const layer = document.createElement('div');
            layer.className = 'textLayer';
            const task = page.render({ canvasContext: canvas.getContext('2d'), viewport, transform: ratio === 1 ? null : [ratio, 0, 0, ratio, 0, 0] });
            renderTask = task;
            await task.promise;
            if (mine !== generation) {
                return;
            }
            pageBox.style.aspectRatio = base.width + ' / ' + base.height;
            pageBox.style.setProperty('--total-scale-factor', String(scale));
            pageBox.replaceChildren(canvas, layer);
            const layerTask = new pdfjs.TextLayer({ textContentSource: page.streamTextContent(), container: layer, viewport });
            textLayer = layerTask;
            await layerTask.render();
            if (mine !== generation) {
                return;
            }
            markSpans(layerTask.textDivs);
        } catch (error) {
            if (mine !== generation || (error && error.name === 'RenderingCancelledException') || (error && error.name === 'AbortException')) {
                return;
            }
            fail();
        }
    }

    function markSpans(spans) {
        if (terms.length === 0) {
            return;
        }
        for (const span of spans || []) {
            const text = fold(span.textContent);
            if (terms.some((term) => text.includes(term))) {
                span.classList.add('x-pdf-mark');
            }
        }
    }

    function showControls() {
        input.value = String(current);
        prevBtn.disabled = current <= 1;
        nextBtn.disabled = current >= total;
        zoomEl.textContent = Math.round(ZOOMS[zoom] * 100) + '%';
        statusEl.textContent = fmt(d.status, { n: current, N: total });
        rangeEl.textContent = '';
        const focused = document.activeElement;
        if (focused === prevBtn || focused === nextBtn) {
            if (focused.disabled) {
                pagesEl.focus({ preventScroll: true });
            }
        }
    }

    function goTo(page, focusPages) {
        current = Math.min(total, Math.max(1, page));
        showControls();
        pagesEl.scrollTop = 0;
        pagesEl.scrollLeft = 0;
        if (focusPages) {
            pagesEl.focus({ preventScroll: true });
            root.scrollIntoView({ block: 'start', behavior: 'auto' });
        }
        draw();
    }

    function setZoom(step) {
        const next = Math.min(ZOOMS.length - 1, Math.max(0, zoom + step));
        if (next === zoom) {
            return;
        }
        zoom = next;
        showControls();
        draw();
    }

    // Controls.
    prevBtn.addEventListener('click', () => goTo(current - 1, false));
    nextBtn.addEventListener('click', () => goTo(current + 1, false));
    $('pdf-zoom-out').addEventListener('click', () => setZoom(-1));
    $('pdf-zoom-in').addEventListener('click', () => setZoom(1));

    $('pdf-form').addEventListener('submit', (event) => {
        event.preventDefault();
        const wanted = Number(input.value);
        if (input.value.trim() === '' || !Number.isInteger(wanted) || wanted < 1 || wanted > total) {
            rangeEl.textContent = fmt(d.range, { n: total });
            input.value = String(current);
            input.focus();
            return;
        }
        rangeEl.textContent = '';
        goTo(wanted, true);
    });

    // Arrow keys turn the page on the two buttons, and in the page area when it cannot scroll sideways. Home and End jump to the ends.
    // Nothing is caught outside these three elements.
    function onKey(event) {
        if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
            return;
        }
        const canScrollSideways = event.currentTarget === pagesEl && pagesEl.scrollWidth > pagesEl.clientWidth + 1;
        if (event.key === 'ArrowLeft' && !canScrollSideways) {
            event.preventDefault();
            goTo(current - 1, false);
        } else if (event.key === 'ArrowRight' && !canScrollSideways) {
            event.preventDefault();
            goTo(current + 1, false);
        } else if (event.key === 'Home' && event.currentTarget !== pagesEl) {
            event.preventDefault();
            goTo(1, false);
        } else if (event.key === 'End' && event.currentTarget !== pagesEl) {
            event.preventDefault();
            goTo(total, false);
        }
    }
    prevBtn.addEventListener('keydown', onKey);
    nextBtn.addEventListener('keydown', onKey);
    pagesEl.addEventListener('keydown', onKey);
    // In the page area Home and End scroll the page; only with focus on the area itself and a page that does not scroll do they jump.
    pagesEl.addEventListener('keydown', (event) => {
        if (event.target !== pagesEl || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
            return;
        }
        if (pagesEl.scrollHeight > pagesEl.clientHeight + 1) {
            return;
        }
        if (event.key === 'Home') {
            event.preventDefault();
            goTo(1, false);
        } else if (event.key === 'End') {
            event.preventDefault();
            goTo(total, false);
        }
    });

    // A change of width (turning the phone, resizing the window) draws the page again at the new size.
    if ('ResizeObserver' in window) {
        let timer = 0;
        new ResizeObserver(() => {
            if (Math.abs(pagesEl.clientWidth - lastWidth) < 2) {
                return;
            }
            lastWidth = pagesEl.clientWidth;
            clearTimeout(timer);
            timer = setTimeout(draw, 150);
        }).observe(pagesEl);
    }

    // Search: the whole book is read only when someone searches, page by page, so that a phone does not download it for nothing.
    async function buildIndex() {
        if (indexing) {
            return;
        }
        indexing = true;
        for (let number = 1; number <= total; number++) {
            if (failed) {
                return;
            }
            try {
                const page = await doc.getPage(number);
                const content = await page.getTextContent();
                raw[number] = content.items.map((item) => item.str).join(' ').replace(/\s+/g, ' ');
                page.cleanup();
            } catch (e) {
                raw[number] = '';
            }
            folded[number] = fold(raw[number]);
            indexed = number;
            if (number % 25 === 0 && terms.length > 0) {
                refreshHits();
            }
        }
        refreshHits();
    }

    function snippet(number) {
        const text = raw[number] || '';
        const at = Math.max(0, folded[number].indexOf(terms[0]) - 60);

        return { before: at > 0 ? '… ' : '', body: text.slice(at, at + 170), after: ' …' };
    }

    function snippetNode(parts) {
        const text = parts.body;
        const holder = document.createElement('span');
        holder.append(document.createTextNode(parts.before));
        const inner = document.createElement('span');
        holder.append(inner, document.createTextNode(parts.after));
        return fill(inner, text);
    }

    function fill(holder, text) {
        // Highlight only when folding keeps every position, so a mark never lands in the wrong place.
        const flat = fold(text);
        if (flat.length !== text.length) {
            holder.textContent = text;

            return holder.parentNode;
        }
        const marked = new Array(text.length).fill(false);
        for (const term of terms) {
            let from = flat.indexOf(term);
            while (from >= 0) {
                for (let k = from; k < from + term.length; k++) {
                    marked[k] = true;
                }
                from = flat.indexOf(term, from + term.length);
            }
        }
        let k = 0;
        while (k < text.length) {
            let end = k;
            while (end < text.length && marked[end] === marked[k]) {
                end++;
            }
            const piece = text.slice(k, end);
            if (marked[k]) {
                const mark = document.createElement('mark');
                mark.textContent = piece;
                holder.appendChild(mark);
            } else {
                holder.appendChild(document.createTextNode(piece));
            }
            k = end;
        }

        return holder.parentNode;
    }

    function refreshHits() {
        hits = [];
        if (terms.length > 0) {
            for (let number = 1; number <= indexed; number++) {
                if (terms.every((term) => folded[number].includes(term))) {
                    hits.push(number);
                }
            }
        }
        matchBtn.disabled = hits.length === 0;
        const listEl = $('pdf-hitlist');
        if (terms.length === 0) {
            hitsEl.hidden = true;
            $('pdf-found').textContent = '';
            listEl.replaceChildren();

            return;
        }
        const done = indexed >= total;
        let line = '';
        if (hits.length > 0) {
            line = hits.length === 1 ? d.foundOne : fmt(d.foundMany, { n: hits.length });
        } else if (done) {
            line = d.foundNone;
        }
        if (!done) {
            line += (line ? ' ' : '') + fmt(d.reading, { i: indexed, n: total });
        }
        // The one permanent live line: only its text changes.
        $('pdf-found').textContent = line;
        hitsEl.hidden = false;
        // While the list holds the focus (a reader is tabbing through it), leave it alone and update only the line above.
        if (listEl.contains(document.activeElement)) {
            return;
        }
        const children = [];
        if (hits.length > 0) {
            const list = document.createElement('ul');
            list.className = 'x-pdf-hitlist';
            for (const number of hits.slice(0, 60)) {
                const item = document.createElement('li');
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'x-pdf-hit';
                const label = document.createElement('b');
                label.textContent = fmt(d.snippetPage, { n: number });
                button.append(label, snippetNode(snippet(number)));
                button.addEventListener('click', () => goTo(number, true));
                item.appendChild(button);
                list.appendChild(item);
            }
            if (hits.length > 60) {
                const more = document.createElement('li');
                more.className = 'x-small x-muted';
                more.style.padding = '.5rem .75rem';
                more.textContent = fmt(d.more, { n: hits.length - 60 });
                list.appendChild(more);
            }
            children.push(list);
        }
        listEl.replaceChildren(...children);
    }

    function onQuery() {
        const before = terms.join(' ');
        terms = words(search.value);
        if (terms.join(' ') !== before) {
            for (const span of pageBox.querySelectorAll('.x-pdf-mark')) {
                span.classList.remove('x-pdf-mark');
            }
            if (textLayer && textLayer.textDivs) {
                markSpans(textLayer.textDivs);
            } else {
                const spans = pageBox.querySelectorAll('.textLayer span');
                markSpans(spans);
            }
        }
        if (terms.length > 0) {
            buildIndex();
        }
        refreshHits();
    }

    function clearSearch() {
        search.value = '';
        onQuery();
        search.focus();
    }

    function nextMatch() {
        if (hits.length === 0) {
            return;
        }
        const after = hits.find((number) => number > current);
        goTo(after === undefined ? hits[0] : after, true);
    }

    let queryTimer = 0;
    search.addEventListener('input', () => {
        clearTimeout(queryTimer);
        queryTimer = setTimeout(onQuery, 200);
    });
    search.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            clearTimeout(queryTimer);
            onQuery();
            nextMatch();
        }
    });
    matchBtn.addEventListener('click', nextMatch);
    $('pdf-clear').addEventListener('click', clearSearch);

    showControls();
    await draw();
}
