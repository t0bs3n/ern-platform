/*
 * The drawings of the atlas (R9-18 to R9-21), on the page /atlas only. Needs the platform's own copy of d3 (/vendor/d3/<version>/).
 * It reads the generated files of the build the page names (docs/DATA_MODEL.md, "The generated files"). Without scripts, or when
 * anything fails, the page keeps its list of topics. Titles and names reach the page only as text nodes, never as HTML.
 */
(function () {
    'use strict';

    const SCRIPT = document.currentScript?.src;
    const $ = (id) => document.getElementById(id);
    const box = $('atlas');
    if (!box || !window.d3) {
        return;
    }

    // The places in one work of works.json (App\Atlas\AtlasBuilder::FIELDS).
    const TITLE = 0, YEAR = 1, AUTHORS = 2, VENUE = 3, ADDRESS = 4, DOI = 5, CITED = 6, TYPE = 7, REVIEWED = 8, OPEN = 9, TOPICS = 10, THEMES = 11, METHOD = 12, COUNTRIES = 13, PEOPLE = 14;
    const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const TIME = calm ? 0 : 650;
    // The same width as in ern.css, where the zoom buttons change their corner.
    const phone = window.matchMedia('(max-width: 639px)');
    // So many single works are drawn. Fewer on a phone, so that a finger can hit them.
    const most = () => (phone.matches ? 120 : 450);
    const FIRST = 2010;
    // The bars begin here. Older works count in "until" and can be chosen with the fields.
    const FIRST_BAR = 2000;
    const SHOWN = 8, COPIED = 200;

    // "second" is another topic a work must have too. The years are 0 where nothing is set.
    const FREE = { topic: -1, theme: -1, method: -1, second: -1, country: -1, person: -1, query: '', work: -1 };
    const EVERYTHING = { ...FREE, from: 0, to: 0, reviewed: false };
    const QUESTIONS = { topics: 'What is studied?', people: 'Who studies it?', world: 'Where?', gaps: 'What is missing?' };

    const state = { view: 'topics', ...EVERYTHING, sort: 'cited', shown: SHOWN, table: 'method' };
    let meta, works, links = null, linksFailed = false;
    let width = 0, height = 0, kind = '', root = null, from = null, now = 0, recent = 0, color = null, zoomer = null, onZoom = null;

    const number = (n) => n.toLocaleString('en-US');
    const count = (n) => number(n) + (n === 1 ? ' work' : ' works');
    const style = (name) => getComputedStyle(box).getPropertyValue(name).trim();
    const byCitations = (a, b) => works[b][CITED] - works[a][CITED] || a - b;

    /** Without accents and in small letters, as the pre-alpha made its addresses. */
    const bare = (text) => text.normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

    // For the search also the letters that are no accents: "orsted" finds "Ørsted".
    const LETTERS = { ø: 'o', ł: 'l', đ: 'd', ð: 'd', þ: 'th', ß: 'ss', æ: 'ae', œ: 'oe', ı: 'i', ħ: 'h' };
    const plain = (text) => bare(text).replace(/[øłđðþßæœıħ]/g, (letter) => LETTERS[letter]);

    /** An element with text or other elements in it. Everything that is not an element becomes a text node. */
    function el(tag, attributes, ...content) {
        const node = document.createElement(tag);
        for (const [name, value] of Object.entries(attributes || {})) {
            if (typeof value === 'function') {
                node.addEventListener(name, value);
            } else {
                node.setAttribute(name, value);
            }
        }
        node.append(...content.flat().filter((part) => part !== null && part !== ''));

        return node;
    }

    // ---------- loading ----------

    class Gone extends Error {}

    async function read(address, progress) {
        const answer = await fetch(address);
        if (answer.status === 404) {
            throw new Gone(address);
        }
        if (!answer.ok) {
            throw new Error(address + ' ' + answer.status);
        }
        if (!progress || !answer.body) {
            return answer.json();
        }
        const reader = answer.body.getReader();
        const parts = [];
        let got = 0;
        for (;;) {
            const { done, value } = await reader.read();
            if (done) {
                break;
            }
            parts.push(value);
            got += value.length;
            progress(got);
        }

        return JSON.parse(await new Blob(parts).text());
    }

    function failed(error) {
        box.hidden = true;
        $('atlas-list').hidden = false;
        $('atlas-gone').textContent = error instanceof Gone ? 'The atlas was updated. Reload the page.' : 'The drawings could not be loaded. Reload the page to try again.';
        $('atlas-gone').hidden = false;
        if (!(error instanceof Gone)) {
            console.error(error);
        }
    }

    async function start() {
        box.hidden = false;
        const size = Number(box.dataset.size) || 0;
        [meta, works] = await Promise.all([read(box.dataset.meta), read(box.dataset.works, (got) => {
            $('atlas-bar').style.width = size ? Math.min(100, got / size * 100) + '%' : '0';
            $('atlas-got').textContent = (got / 1e6).toFixed(1) + ' MB received';
        })]);
        now = Number(meta.day.slice(0, 4));
        recent = now - 3;
        color = d3.interpolateLab(style('--at-lo'), style('--at-hi'));
        startAddresses();
        draw();
        $('atlas-load').remove();
        keepFocus(() => {
            $('atlas-list').hidden = true;
        });
        let wait = 0;
        new ResizeObserver(() => {
            clearTimeout(wait);
            wait = setTimeout(() => {
                const stage = $('atlas-stage');
                // The table is as high as its rows, so only its width counts.
                if (stage.clientWidth !== width || (state.view !== 'gaps' && stage.clientHeight !== height)) {
                    kind = '';
                    from = null;
                    keepFocus(() => {
                        scene();
                        years();
                    });
                }
            }, 150);
        }).observe($('atlas-stage'));
        document.querySelectorAll('#atlas-tabs button').forEach((tab) => tab.addEventListener('click', () => choose({ view: tab.dataset.view })));
        startYears();
        startSearch();
        startTour();
        $('atlas-in').addEventListener('click', () => zoomer && svg.transition().duration(TIME / 2).call(zoomer.scaleBy, 1.7));
        $('atlas-out').addEventListener('click', () => zoomer && svg.transition().duration(TIME / 2).call(zoomer.scaleBy, 1 / 1.7));
        $('atlas-all').addEventListener('click', () => zoomer && svg.transition().duration(TIME).call(zoomer.transform, d3.zoomIdentity));
        read(box.dataset.links).then((list) => {
            links = list;
        }, () => {
            linksFailed = true;
        }).then(() => {
            if (state.work >= 0) {
                scene();
                // Only this part, so that the focus in the panel stays where it is.
                $('atlas-links').replaceChildren(...linkParts(state.work));
            }
        });
    }

    /** Runs something that takes elements away. A focus that is lost by it goes to the same circle, or to the heading. */
    function keepFocus(run) {
        const before = document.activeElement;
        const id = before?.id;
        const same = ['circle', 'work', 'person', 'country', 'cell'].filter((name) => before?.dataset?.[name] !== undefined).map((name) => '[data-' + name + '="' + before.dataset[name] + '"]')[0];
        run();
        // An element that is hidden can keep the focus until the next frame.
        const lost = before !== document.body && (document.activeElement === document.body || before.closest('[hidden]'));
        if (lost && id && $(id) && !$(id).closest('[hidden]')) {
            // A control of the panel that was made anew.
            $(id).focus();
        } else if (lost) {
            ((same && $('atlas-stage').querySelector(same)) || $('atlas-crumb')).focus({ preventScroll: true });
        }
    }

    // ---------- what is chosen ----------

    /** "quiet" is for steps that nobody wants to go back through one by one: a year that plays, a stop of the tour. */
    function choose(change, quiet) {
        Object.assign(state, { work: -1, shown: SHOWN }, change);
        remember(quiet);
        keepFocus(draw);
    }

    function openWork(at) {
        state.work = at;
        remember();
        draw();
        const title = $('atlas-panel').querySelector('h3');
        title.focus({ preventScroll: true });
        $('atlas-panel').scrollTop = 0;
        if (window.innerWidth < 1024) {
            $('atlas-panel').scrollIntoView({ block: 'start', behavior: calm ? 'auto' : 'smooth' });
        }
    }

    function closeWork() {
        const at = state.work;
        state.work = -1;
        remember();
        draw();
        const circle = $('atlas-svg').querySelector('[data-work="' + at + '"]');
        (circle || $('atlas-crumb')).focus({ preventScroll: window.innerWidth >= 1024 });
    }

    /**
     * The works that match everything chosen. "without" leaves one choice out: its own drawing shows all of them, not only the
     * chosen one. Without "all" only the years and "Reviewed works only" count.
     */
    function chosen(without) {
        const fits = (work, field, name) => state[name] < 0 || work[field].includes(state[name]);
        const words = state.query ? plain(state.query).split(/[\s,]+/).filter(Boolean) : [];
        const inYears = (year) => without === 'years' || !(state.from || state.to) || (year && year >= state.from && (!state.to || year <= state.to));
        const list = [];
        works.forEach((work, at) => {
            if (!inYears(work[YEAR]) || (state.reviewed && !work[REVIEWED])) {
                return;
            }
            if (without === 'all') {
                list.push(at);
            } else if ((without === 'topic' || (fits(work, TOPICS, 'topic') && fits(work, THEMES, 'theme')))
                && words.every((word) => searchText(at).includes(word)) && fits(work, TOPICS, 'second') && (state.method < 0 || work[METHOD] === state.method)
                && (without === 'country' || fits(work, COUNTRIES, 'country')) && (without === 'person' || fits(work, PEOPLE, 'person'))) {
                list.push(at);
            }
        });

        return list;
    }

    /** How many works of the list each topic, theme, country or person has. */
    function tally(list, field) {
        const found = new Map();
        for (const at of list) {
            for (const one of works[at][field]) {
                found.set(one, (found.get(one) || 0) + 1);
            }
        }

        return found;
    }

    const top = (found, most) => [...found].sort((a, b) => b[1] - a[1] || a[0] - b[0]).slice(0, most);
    const nameOf = {
        topic: (at) => meta.topics[at][2], theme: (at) => meta.themes[at][1], method: (at) => meta.methods[at][2], second: (at) => meta.topics[at][2],
        country: (at) => meta.countries[at][1], person: (at) => meta.people[at][0],
    };

    function draw() {
        document.querySelectorAll('#atlas-tabs button').forEach((tab) => tab.setAttribute('aria-pressed', String(tab.dataset.view === state.view)));
        chips();
        scene();
        years();
        panel();
        announce();
    }

    let saying = 0;

    /** For screen readers: what is shown now, once, when nothing changes any more. Playing years and the tour stay silent. */
    function announce() {
        clearTimeout(saying);
        if (!drawnOnce) {
            drawnOnce = true;

            return;
        }
        saying = setTimeout(() => {
            if (state.work >= 0) {
                // Whoever opens a work stands on its title. After "Back" and "Forward" of the browser nobody does.
                $('atlas-said').textContent = $('atlas-panel').contains(document.activeElement) ? '' : works[state.work][TITLE];
            } else if (!playing && $('atlas-guide').hidden) {
                $('atlas-said').textContent = [$('atlas-crumb').textContent, yearWords(), count(chosen().length)].filter(Boolean).join(', ');
            }
        }, 700);
    }

    let drawnOnce = false;

    /** The chosen years in words, or nothing. */
    function yearWords() {
        const { from: a, to: b } = state;

        return a && b ? (a === b ? String(a) : a + ' to ' + b) : a ? 'Since ' + a : b ? 'Until ' + b : '';
    }

    /** What narrows the atlas now. The topic and the theme stand in the heading of their own question. */
    function chips() {
        const set = Object.keys(nameOf).filter((name) => state[name] >= 0 && !(state.view === 'topics' && state.topic >= 0 && (name === 'topic' || name === 'theme')));
        const remove = (name) => (name === 'topic' ? { topic: -1, theme: -1 } : { [name]: -1 });
        const list = set.map((name) => el('button', { type: 'button', class: 'x-chip', 'aria-label': 'Remove ' + nameOf[name](state[name]), click: () => choose(remove(name)) },
            nameOf[name](state[name]) + ' ×'));
        const chip = (name, change) => list.push(el('button', { type: 'button', class: 'x-chip', 'aria-label': 'Remove ' + name, click: () => choose(change) }, name + ' ×'));
        if (state.query) {
            chip('“' + state.query + '”', { query: '' });
        }
        if (yearWords()) {
            chip(yearWords(), { from: 0, to: 0 });
        }
        if (state.reviewed) {
            chip('Reviewed works only', { reviewed: false });
        }
        if (list.length > 1) {
            list.push(el('button', { type: 'button', class: 'x-chip', click: () => choose(EVERYTHING) }, 'Clear all'));
        }
        $('atlas-chips').replaceChildren(...(list.length ? list : [el('span', { class: 'x-small x-muted' }, 'No filters set. Whatever you click narrows the atlas, and the filter stays when you change the question.')]));
    }

    // ---------- the drawing ----------

    const svg = d3.select('#atlas-svg');

    /** An empty stage when another drawing comes. Says whether it is a new one. */
    function fresh(name) {
        if (kind === name) {
            return false;
        }
        svg.interrupt().selectAll('*').interrupt();
        svg.selectAll('*').remove();
        svg.on('.zoom', null).style('touch-action', null);
        svg.node().__zoom = d3.zoomIdentity;
        zoomer = onZoom = null;
        root = svg.append('g');
        kind = name;

        return true;
    }

    const shade = (part) => color(Math.max(0, Math.min(1, part)));
    const newShare = (list) => (list.length ? list.filter((at) => works[at][YEAR] >= recent).length / list.length : 0);
    const shareColor = (list) => shade((newShare(list) - 0.25) / 0.6);
    const yearColor = (at) => shade(((works[at][YEAR] || 2016) - FIRST) / (now - FIRST));

    function scene() {
        $('atlas-stage').dataset.view = state.view;
        $('atlas-zoom').hidden = state.view !== 'people' && state.view !== 'world';
        $('atlas-gaps').hidden = state.view !== 'gaps';
        width = $('atlas-stage').clientWidth;
        height = $('atlas-stage').clientHeight;
        svg.attr('viewBox', '0 0 ' + width + ' ' + height);
        hideTip();
        if (state.view === 'people') {
            scenePeople();
        } else if (state.view === 'world') {
            sceneWorld();
        } else if (state.view === 'gaps') {
            sceneGaps();
        } else if (state.topic < 0) {
            sceneTopics();
        } else if (state.theme < 0) {
            sceneThemes();
        } else {
            sceneWorks();
        }
    }

    function head(steps, hint) {
        const parts = [];
        steps.forEach(([name, change], at) => {
            if (at) {
                parts.push(' › ');
            }
            parts.push(change ? el('button', { type: 'button', click: () => choose(change) }, name) : name);
        });
        $('atlas-crumb').replaceChildren(...parts);
        $('atlas-hint').textContent = hint;
    }

    function key(before, after) {
        $('atlas-key').replaceChildren(el('span', {}, before, el('i'), after));
    }

    function shareKey(narrowed) {
        key('Newer research', 'darker = more of it since ' + recent);
        if (narrowed) {
            $('atlas-key').prepend(el('span', {}, 'Pale ring = all works, filled = works that match your filters'));
        }
    }

    /** A name in lines that fit into a circle of this size. */
    function lines(name, radius, size) {
        const most = Math.max(6, radius * 1.72 / (size * 0.56));
        const out = [''];
        for (const word of name.split(' ')) {
            const line = (out[out.length - 1] + ' ' + word).trim();
            if (line.length <= most) {
                out[out.length - 1] = line;
            } else {
                out.push(word);
            }
        }

        return out.filter(Boolean);
    }

    /** The name and the number in a circle; below it when the circle is too small. */
    function label(group, circle) {
        group.selectAll('*').remove();
        const text = group.append('text').attr('text-anchor', 'middle').attr('fill', style('--at-ink'));
        const add = (words, y, weight) => text.append('tspan').attr('x', 0).attr('y', y).style('font-weight', weight).text(words);
        const longest = Math.max(...circle.name.split(' ').map((word) => word.length));
        let size = Math.max(12, Math.min(20, circle.r / 4.1));
        if (longest * size * 0.58 > circle.r * 1.86) {
            size = circle.r * 1.86 / longest / 0.58;
        }
        const inside = lines(circle.name, circle.r, size);
        if (size >= 10 && inside.length * size * 1.12 + size <= circle.r * 1.9) {
            text.style('font-size', size + 'px');
            inside.forEach((line, at) => add(line, (at - (inside.length - 1) / 2 - 0.35) * size * 1.12 + size * 0.35, 600));
            add(number(circle.list.length), ((inside.length + 1) / 2 - 0.35) * size * 1.12 + size * 0.35, 400);
        } else if (circle.outside && circle.r > 0) {
            const parts = circle.name.split(' ').length > 2 ? circle.name.split(/ (?=and )/) : [circle.name];
            const top = circle.y > height - 60 ? -circle.r - 6 - parts.length * 14 : circle.r + 14;
            text.style('font-size', '12px');
            // The name stays inside the picture at the left and the right edge.
            const half = Math.max(...parts.map((part) => part.length)) * 3.6;
            const shift = Math.max(0, half - circle.x) - Math.max(0, circle.x + half - width);
            text.attr('transform', 'translate(' + shift + ',0)');
            [...parts, number(circle.list.length)].forEach((line, at) => add(line, top + at * 14, at < parts.length ? 600 : 400));
        }
    }

    /**
     * Named circles that can be opened: the topics and the themes. The ring stands for all works, the filled part for those
     * that match the filters. Says whether there is a difference.
     */
    function bubbles(circles, isNew, open, over) {
        const narrowed = circles.some((d) => d.list.length !== d.all);
        const inner = (d) => (d.list.length ? Math.max(2.5, d.r * Math.sqrt(d.list.length / d.all)) : 0);
        const matches = (d) => (narrowed ? number(d.list.length) + ' of ' + count(d.all) + (d.list.length === 1 ? ' matches' : ' match') : count(d.all));
        const start = from || [width / 2, height / 2];
        const old = root.selectAll('g.x-atlas-b').data(circles, (d) => d.id);
        old.exit().remove();
        const added = old.enter().append('g').attr('class', 'x-atlas-b').attr('role', 'button')
            .attr('transform', (d) => 'translate(' + (isNew ? start : [d.x, d.y]) + ')');
        added.append('circle').attr('class', 'x-atlas-o').attr('r', 0);
        added.append('circle').attr('class', 'x-atlas-f').attr('r', 0).style('pointer-events', 'none');
        added.append('g').attr('class', 'x-atlas-t');
        const all = added.merge(old).attr('data-circle', (d) => d.id);
        manyDots(all, circles[0]?.id, (d) => d.name + ', ' + matches(d), open,
            (event, d) => tip(event, d.name, matches(d) + (d.list.length ? ', ' + Math.round(newShare(d.list) * 100) + '% since ' + recent : ''), d.about));
        all.on('pointermove.over focus.over', (event, d) => over?.(d)).on('pointerleave.over blur.over', () => over?.(null));
        all.transition().duration(TIME).attr('transform', (d) => 'translate(' + d.x + ',' + d.y + ')');
        all.select('.x-atlas-o').attr('stroke', style('--at-edge')).attr('fill', style('--at-ring')).transition().duration(TIME).attr('r', (d) => d.r);
        all.select('.x-atlas-f').attr('fill', (d) => shareColor(d.list)).transition().duration(TIME).attr('r', inner);
        all.each(function (d) {
            label(d3.select(this).select('g'), d);
        });

        return narrowed;
    }

    function sceneTopics() {
        const isNew = fresh('topics');
        if (isNew) {
            root.append('g').attr('class', 'x-atlas-lines');
        }
        const lists = meta.topics.map(() => []);
        for (const at of chosen('topic')) {
            works[at][TOPICS].forEach((topic) => lists[topic].push(at));
        }
        // The stored places keep related topics side by side; the circles grow from there until they fill the stage.
        const layout = meta.layouts[width < 620 ? 1 : 0];
        const items = meta.topics.map((topic, at) => ({
            id: at, name: topic[2], about: topic[3], list: lists[at], all: topic[4], outside: true, size: topic[4],
            place: [layout.topics[at][0] / layout.width * width, layout.topics[at][1] / layout.height * height],
        })).filter((item) => item.size);
        const circles = items.length ? packed(items, 4) : [];
        const places = new Map(circles.map((circle) => [circle.id, circle]));
        const relatives = (circle) => {
            const near = circle ? meta.relations.filter((r) => r[0] === circle.id || r[1] === circle.id).sort((a, b) => b[2] - a[2]).slice(0, 4) : [];
            root.select('.x-atlas-lines').selectAll('path').data(near).join('path')
                .attr('d', (r) => 'M' + [places.get(r[0]).x, places.get(r[0]).y] + 'L' + [places.get(r[1]).x, places.get(r[1]).y])
                .attr('stroke', style('--at-sel')).attr('stroke-opacity', 0.55).attr('stroke-width', (r) => 2 + r[2] * 22);
        };
        const narrowed = bubbles(circles, isNew, (circle) => {
            from = [circle.x, circle.y];
            choose({ topic: circle.id, theme: -1 });
        }, relatives);
        head([[QUESTIONS.topics, null]], phone.matches ? 'Tap a circle to go inside.' : 'Each circle is a topic, sized by its number of works. Neighbors are related. Click a circle to go inside.');
        shareKey(narrowed);
    }

    /**
     * Circles pushed apart until they fill the stage without covering each other. An item with a place starts there and is
     * drawn back to it; the others start in a spiral, the first ones in the middle.
     */
    function packed(items, gap) {
        // Opening a work or setting a filter leaves the circles where they are: worked out once, used again.
        const name = [kind, width, height, items.map((item) => item.id + ':' + item.size)].join('|');
        let places = known.get(name);
        if (!places) {
            places = new Map(pack(items, gap).map(({ id, r, x, y }) => [id, { r, x, y }]));
            known.set(name, places);
            if (known.size > 12) {
                known.delete(known.keys().next().value);
            }
        }

        return items.map((item) => ({ ...item, ...places.get(item.id) }));
    }

    const known = new Map();

    function pack(items, gap) {
        const total = d3.sum(items, (d) => d.size);
        const largest = Math.sqrt(d3.max(items, (d) => d.size));
        let nodes = [];
        for (let fill = items.length < 4 ? 0.34 : 0.64; fill > 0.2; fill -= 0.05) {
            const scale = Math.min(Math.sqrt(fill * width * height / (Math.PI * total)), (Math.min(width, height) / 2 - 10) * 0.62 / largest);
            let before = 0;
            nodes = items.map((item, at) => {
                const turn = at * 2.4;
                // As far out as the circles before it need room, so that the stage is filled evenly from the start.
                const out = Math.sqrt((before + item.size / 2) / total) * 0.48;
                before += item.size;
                const [x, y] = item.place || [width / 2 + Math.cos(turn) * out * width, height / 2 + Math.sin(turn) * out * height];

                return { ...item, r: Math.sqrt(item.size) * scale, x, y };
            });
            const many = items.length > 120;
            const forces = d3.forceSimulation(nodes)
                .force('x', d3.forceX((d) => (d.place ? d.place[0] : width / 2)).strength(many ? 0 : 0.035 * height / width))
                .force('y', d3.forceY((d) => (d.place ? d.place[1] : height / 2)).strength(many ? 0 : 0.035 * Math.min(2, width / height)))
                .force('apart', d3.forceCollide((d) => d.r + gap / 2).iterations(3)).stop();
            for (let step = 0; step < (many ? 70 : 260); step++) {
                forces.tick();
                for (const node of nodes) {
                    node.x = Math.max(node.r + 6, Math.min(width - node.r - 6, node.x));
                    node.y = Math.max(node.r + 6, Math.min(height - node.r - 6, node.y));
                }
            }
            if (covered(nodes) <= nodes.length * 0.02) {
                break;
            }
        }

        return nodes;
    }

    function covered(nodes) {
        const tree = d3.quadtree(nodes, (d) => d.x, (d) => d.y);
        const largest = d3.max(nodes, (d) => d.r);
        let bad = 0;
        for (const node of nodes) {
            const reach = node.r + largest;
            tree.visit((branch, left, top, right, bottom) => {
                if (!branch.length && branch.data !== node && Math.hypot(branch.data.x - node.x, branch.data.y - node.y) < branch.data.r + node.r - 1.5) {
                    bad++;
                }

                return left > node.x + reach || right < node.x - reach || top > node.y + reach || bottom < node.y - reach;
            });
        }

        return bad;
    }

    function sceneThemes() {
        const isNew = fresh('themes' + state.topic);
        const all = tally([...works.keys()].filter((at) => works[at][TOPICS].includes(state.topic)), THEMES);
        const lists = new Map([...all.keys()].map((theme) => [theme, []]));
        for (const at of chosen()) {
            works[at][THEMES].forEach((theme) => lists.get(theme).push(at));
        }
        // The topic's own themes come first when there are too many for the stage.
        const weight = ([theme]) => all.get(theme) * (meta.themes[theme][2] === state.topic ? 1.6 : 1);
        const shown = [...lists].sort((a, b) => weight(b) - weight(a) || a[0] - b[0]).slice(0, width < 620 ? 14 : 22);
        const circles = shown.length ? packed(shown.map(([theme, list]) => ({ id: theme, name: meta.themes[theme][1], list, all: all.get(theme), size: all.get(theme) })), 2) : [];
        const narrowed = bubbles(circles, isNew, (circle) => {
            from = [circle.x, circle.y];
            choose({ theme: circle.id });
        });
        head([['All topics', { topic: -1, theme: -1 }], [meta.topics[state.topic][2], null]],
            circles.length ? 'What this topic is made of. Click a circle to see the single works. A work can be in several circles.' : 'No theme was found in these works. They stand in the list.');
        shareKey(narrowed);
    }

    function sceneWorks() {
        const isNew = fresh('works' + state.topic + '-' + state.theme);
        const all = chosen().sort(byCitations);
        const list = all.slice(0, most());
        if (state.work >= 0 && !list.includes(state.work)) {
            list.push(state.work);
        }
        if (isNew) {
            root.append('g').attr('class', 'x-atlas-lines');
            root.append('g').attr('class', 'x-atlas-dots');
            root.append('g').attr('class', 'x-atlas-names');
        }
        const circles = list.length ? packed(list.map((at) => ({ id: at, size: 14 + Math.sqrt(works[at][CITED]) * 3.2 + (list.length < 40 ? 14 : 0) })), list.length > 150 ? 1 : 2) : [];
        circles.forEach((circle) => {
            circle.r = Math.min(circle.r, 60);
        });
        const places = new Map(circles.map((circle) => [circle.id, circle]));
        const me = places.get(state.work);
        const near = new Set();
        if (me && links) {
            links[me.id][0].filter((at) => places.has(at)).forEach((at) => near.add(at));
            circles.filter((circle) => links[circle.id][0].includes(me.id)).forEach((circle) => near.add(circle.id));
        }
        const pale = (at) => Boolean(me) && at !== me.id && !near.has(at);

        root.select('.x-atlas-lines').selectAll('path').data(circles.filter((circle) => near.has(circle.id)), (d) => d.id).join('path')
            .attr('d', (d) => 'M' + [me.x, me.y] + 'L' + [d.x, d.y]).attr('stroke', style('--at-sel')).attr('stroke-width', 1.6).attr('stroke-opacity', 0.6);

        const start = from || [width / 2, height / 2];
        const dots = root.select('.x-atlas-dots').selectAll('circle').data(circles, (d) => d.id).join((enter) => enter.append('circle')
            .attr('class', 'x-atlas-b').attr('role', 'button').attr('data-work', (d) => d.id).attr('cx', start[0]).attr('cy', start[1]).attr('r', 0));
        manyDots(dots, me ? me.id : list[0], (d) => works[d.id][TITLE], (d) => openWork(d.id), (event, d) => workTip(event, d.id));
        dots.attr('stroke', (d) => style(d.id === state.work ? '--at-sel' : '--at-edge')).attr('stroke-width', (d) => (d.id === state.work ? 4 : 1));
        dots.transition().duration(TIME).attr('cx', (d) => d.x).attr('cy', (d) => d.y).attr('r', (d) => d.r)
            .attr('fill', (d) => yearColor(d.id)).attr('fill-opacity', (d) => (pale(d.id) ? 0.28 : 1));

        const names = root.select('.x-atlas-names');
        if (isNew) {
            names.attr('opacity', 0).transition().delay(TIME * 0.6).duration(TIME / 2).attr('opacity', 1);
        }
        names.selectAll('text').data(circles.filter((circle) => circle.r >= 25 && works[circle.id][AUTHORS]), (d) => d.id).join('text')
            .attr('text-anchor', 'middle').attr('fill', style('--at-ink')).each(function (d) {
                const name = works[d.id][AUTHORS].replace(/ (et al\.|and .*)$/, '');
                const size = Math.min(14, d.r * 1.8 / Math.max(4, name.length) / 0.56);
                const text = d3.select(this);
                text.selectAll('*').remove();
                if (size >= 10) {
                    text.append('tspan').attr('x', d.x).attr('y', d.y).style('font-weight', 600).style('font-size', size + 'px').text(name);
                }
                text.append('tspan').attr('x', d.x).attr('y', d.y + (size >= 10 ? 14 : 4)).style('font-size', '12px').text(works[d.id][YEAR] || '');
            });

        let hint = 'Each circle is one work' + (all.length > most() ? ', the ' + most() + ' most cited of ' + number(all.length) : '') + '. Bigger means more citations. Click one to follow its links.';
        if (me && links) {
            hint = near.size === 1 ? '1 linked work here cites it or is cited by it.' : near.size ? near.size + ' linked works here cite it or are cited by it.' : 'No citation link to another work in this circle.';
        }
        head([['All topics', { topic: -1, theme: -1 }], [meta.topics[state.topic][2], { theme: -1 }], [meta.themes[state.theme][1], null]], hint);
        key(String(FIRST), now + ', darker = newer');
    }

    /**
     * What all circles have in common. One stop for the Tab key, the arrows go from circle to circle in the order of the
     * list: hundreds of stops would be a trap.
     */
    function manyDots(dots, stop, name, open, tell) {
        dots.attr('tabindex', (d) => (d.id === stop ? 0 : -1)).attr('aria-label', name)
            .on('click', (event, d) => open(d))
            .on('keydown', (event, d) => {
                const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key];
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    open(d);
                } else if (step && !event.altKey && !event.ctrlKey && !event.metaKey) {
                    event.preventDefault();
                    const nodes = dots.nodes();
                    const next = nodes[(nodes.indexOf(event.currentTarget) + step + nodes.length) % nodes.length];
                    event.currentTarget.setAttribute('tabindex', -1);
                    next.setAttribute('tabindex', 0);
                    next.focus();
                }
            })
            .on('focus', (event, d) => {
                if (event.currentTarget.matches(':focus-visible')) {
                    if (zoomer && d3.zoomTransform(svg.node()).k > 1) {
                        svg.interrupt().call(zoomer.translateTo, d.x, d.y);
                    }
                    const place = event.currentTarget.getBoundingClientRect();
                    tell({ clientX: place.right, clientY: place.bottom }, d);
                }
            })
            .on('blur pointerleave', hideTip)
            .on('pointermove', (event, d) => {
                if (event.pointerType === 'mouse') {
                    tell(event, d);
                }
            });
    }

    /** Zoom with the buttons, two fingers, or Ctrl and the wheel. One finger and the plain wheel scroll the page. */
    function withZoom(most) {
        zoomer = d3.zoom().scaleExtent([1, most]).translateExtent([[0, 0], [width, height]]).filter((event) => {
            if (event.type === 'wheel') {
                return event.ctrlKey || event.metaKey;
            }
            if (event.type === 'touchstart') {
                return event.touches.length > 1 || d3.zoomTransform(svg.node()).k > 1.01;
            }

            return !event.button;
        }).on('zoom', (event) => {
            root.attr('transform', event.transform);
            svg.style('touch-action', event.transform.k > 1.01 ? 'none' : 'pan-x pan-y');
            onZoom?.(event.transform.k);
        });
        svg.call(zoomer).on('dblclick.zoom', null).style('touch-action', 'pan-x pan-y');
    }

    /** Names that do not cover each other, the first ones win. Each has a box [left, top, right, bottom] and what to write. */
    function spread(names, most, factor) {
        // The zoom buttons keep their corner.
        const boxes = factor > 1 ? [] : [phone.matches ? [width - 170, height - 64, width, height] : [width - 68, 0, width, 170]];
        const shown = [];
        for (const name of names) {
            if (shown.length >= most) {
                break;
            }
            const box = name.box;
            const outside = factor === 1 && (box[0] < 4 || box[2] > width - 4 || box[1] < 2 || box[3] > height - 2);
            if (!outside && !boxes.some((other) => box[0] < other[2] && box[2] > other[0] && box[1] < other[3] && box[3] > other[1])) {
                boxes.push(box);
                shown.push(name);
            }
        }

        return shown;
    }

    function writeNames(names, size) {
        root.select('.x-atlas-names').selectAll('text').data(names, (d) => d.id).join('text')
            .attr('x', (d) => d.x).attr('y', (d) => d.y).attr('text-anchor', 'middle').attr('fill', (d) => (d.inside ? '#fff' : style('--at-ink')))
            .attr('stroke', (d) => (d.inside ? 'none' : '#fff')).attr('stroke-width', size / 4).attr('paint-order', 'stroke')
            .style('font-size', size + 'px').style('font-weight', 600).text((d) => d.name);
    }

    function layers(names) {
        names.forEach((name) => root.append('g').attr('class', name));
    }

    const zoomKey = (...before) => $('atlas-key').replaceChildren(...before.map((text) => el('span', {}, text)), el('span', {}, 'Zoom with the buttons, two fingers, or Ctrl and the wheel'));

    let fitted = null;

    function scenePeople() {
        const isNew = fresh('people');
        const list = chosen('person');
        const found = tally(list, PEOPLE);
        const everything = tally(works.keys(), PEOPLE);
        const narrowed = list.length !== works.length;
        // Somebody who became public today has no place before the night. The lists name them already.
        const drawn = meta.people.map((person, at) => ({ id: at, name: person[0], stored: [person[2], person[3]] })).filter((d) => d.stored[0] !== null && d.stored[1] !== null);
        if (isNew) {
            withZoom(12);
            layers(['x-atlas-lines', 'x-atlas-dots', 'x-atlas-names']);
        }
        const [left, right] = d3.extent(drawn, (d) => d.stored[0]);
        const [upper, lower] = d3.extent(drawn, (d) => d.stored[1]);
        const wide = (width - 48) / Math.max(1, right - left);
        const high = (height - 48) / Math.max(1, lower - upper);
        for (const d of drawn) {
            d.x = width / 2 + (d.stored[0] - (left + right) / 2) * Math.min(wide, high * 1.5);
            d.y = height / 2 + (d.stored[1] - (upper + lower) / 2) * Math.min(high, wide * 1.5);
            d.works = found.get(d.id) || 0;
            d.r = d.works ? 1.5 + 1.3 * Math.sqrt(d.works) * Math.min(1.2, width / 900 + 0.35) : 1.6;
        }
        const places = new Map(drawn.map((d) => [d.id, d]));
        const me = state.person;
        const partners = new Set(coauthors(me).keys());
        const mine = (pair) => pair[0] === me || pair[1] === me;

        root.select('.x-atlas-lines').selectAll('path').data(meta.coauthors.filter((pair) => places.has(pair[0]) && places.has(pair[1]))).join('path')
            .attr('d', (pair) => 'M' + [places.get(pair[0]).x, places.get(pair[0]).y] + 'L' + [places.get(pair[1]).x, places.get(pair[1]).y])
            .attr('stroke', (pair) => style(mine(pair) ? '--at-sel' : '--at-grey')).attr('vector-effect', 'non-scaling-stroke')
            .attr('stroke-opacity', (pair) => (me >= 0 ? (mine(pair) ? 0.9 : 0.18) : places.get(pair[0]).works && places.get(pair[1]).works ? 0.95 : 0.12))
            .attr('stroke-width', (pair) => Math.min(5, 0.7 + pair[2] * 0.35));

        const dots = root.select('.x-atlas-dots').selectAll('circle').data(drawn, (d) => d.id).join((enter) => enter.append('circle').attr('class', 'x-atlas-b').attr('role', 'button').attr('data-person', (d) => d.id))
            .attr('cx', (d) => d.x).attr('cy', (d) => d.y).attr('aria-pressed', (d) => String(d.id === me))
            .attr('fill', (d) => style(d.id === me ? '--at-sel' : d.works ? '--at-mark' : '--at-grey'))
            .attr('stroke', (d) => (d.works || d.id === me ? null : style('--at-rim')))
            .attr('vector-effect', 'non-scaling-stroke').attr('fill-opacity', (d) => (me >= 0 && d.id !== me && !partners.has(d.id) ? 0.25 : d.works ? 0.72 : 0.5));
        const matches = (d) => (narrowed ? number(d.works) + ' of ' + count(everything.get(d.id) || 0) + (d.works === 1 ? ' matches' : ' match') : count(d.works));
        manyDots(dots, places.has(me) ? me : drawn[0]?.id, (d) => d.name + ', ' + matches(d), (d) => choose({ person: d.id === me ? -1 : d.id }),
            (event, d) => tip(event, d.name, meta.people[d.id][1], matches(d)));

        const rank = drawn.filter((d) => (me < 0 ? d.works : d.id === me || partners.has(d.id)))
            .sort((a, b) => (b.id === me) - (a.id === me) || b.works - a.works || a.id - b.id);
        onZoom = (factor) => {
            const shrink = 1 / Math.sqrt(factor);
            const size = 13 / factor;
            dots.attr('r', (d) => d.r * shrink);
            writeNames(spread(rank.map((d) => {
                const half = d.name.length * size * 0.29;
                const y = d.y - d.r * shrink;

                return { id: d.id, name: d.name, x: d.x, y: y - size * 0.3, box: [d.x - half, y - size * 1.25, d.x + half, y - size * 0.1] };
            }), me >= 0 ? 60 : width / 34 + factor * 14, factor), size);
        };
        onZoom(d3.zoomTransform(svg.node()).k);

        if (isNew || fitted !== me) {
            fitted = me;
            const group = me >= 0 ? [me, ...partners].filter((at) => places.has(at)).map((at) => places.get(at)) : [];
            let view = d3.zoomIdentity;
            if (places.has(me)) {
                const [a, b] = d3.extent(group, (d) => d.x);
                const [c, e] = d3.extent(group, (d) => d.y);
                const factor = Math.max(1, Math.min(5, (width - 150) / (b - a + 60), (height - 110) / (e - c + 40)));
                view = d3.zoomIdentity.translate(width / 2, height / 2).scale(factor).translate(-(a + b) / 2, -(c + e) / 2);
            }
            // Inside the limits of the zoom, otherwise the drawing would jump at the first drag.
            const stage = [[0, 0], [width, height]];
            svg.transition().duration(TIME).call(zoomer.transform, zoomer.constrain()(view, stage, stage));
        }

        let hint = 'A dot is a person with at least four works, a line means they published together. Click someone.';
        const lines = [...partners].filter((at) => places.has(at)).length;
        if (!meta.people.length) {
            hint = 'Nobody has four works in the atlas yet.';
        } else if (!drawn.length) {
            hint = 'The drawing of the people is made every night. Come back tomorrow.';
        } else if (me >= 0 && !places.has(me)) {
            hint = 'This person gets a place in the drawing tonight.';
        } else if (me >= 0) {
            hint = partners.size ? 'Lines lead to ' + lines + (lines === 1 ? ' co-author' : ' co-authors') + ' in the atlas.' + (lines < partners.size ? ' The others get a place tonight.' : '') : 'No co-author with four or more works in the atlas.';
        }
        head([[me >= 0 ? nameOf.person(me) : 'People and who they write with', null]], hint);
        zoomKey(narrowed ? 'Bigger = more works that match your filters' : 'Bigger = more works');
    }

    /** Who published with this person, and how often. */
    function coauthors(person) {
        const found = new Map();
        if (person >= 0) {
            for (const [a, b, together] of meta.coauthors) {
                if (a === person || b === person) {
                    found.set(a === person ? b : a, together);
                }
            }
        }

        return found;
    }

    function sceneWorld() {
        const isNew = fresh('world');
        const map = meta.map;
        const scale = Math.min(width / map.width, height / map.height);
        const left = (width - map.width * scale) / 2;
        const upper = (height - map.height * scale) / 2;
        const list = chosen('country');
        const found = tally(list, COUNTRIES);
        const narrowed = list.length !== works.length;
        const me = state.country;
        const together = tally(me >= 0 ? chosen() : [], COUNTRIES);
        together.delete(me);
        if (isNew) {
            withZoom(14);
            // The dots of the map of "About Us", as one line of points.
            root.append('path').attr('transform', 'translate(' + left + ',' + upper + ') scale(' + scale + ')').attr('fill', 'none')
                .attr('stroke', style('--at-land')).attr('stroke-width', map.radius * 2).attr('stroke-linecap', 'round').attr('d', map.dots.map((dot) => 'M' + dot + 'h0').join(''));
            layers(['x-atlas-lines', 'x-atlas-dots', 'x-atlas-names']);
        }
        const most = Math.max(1, ...found.values());
        const drawn = meta.countries.map((country, at) => ({
            id: at, name: country[1], all: country[4], works: found.get(at) || 0, x: left + country[2] * scale, y: upper + country[3] * scale,
        }));
        drawn.forEach((d) => {
            d.r = Math.max(2.5, Math.sqrt(d.works / most) * (width < 620 ? 20 : 34));
        });
        drawn.sort((a, b) => b.works - a.works || a.id - b.id);
        const places = new Map(drawn.map((d) => [d.id, d]));
        const mine = places.get(me);
        if (mine) {
            // The last one lies on top.
            drawn.push(...drawn.splice(drawn.indexOf(mine), 1));
        }

        root.select('.x-atlas-lines').selectAll('path').data(mine ? [...together] : [], (d) => d[0]).join('path').attr('d', ([at]) => {
            const other = places.get(at);
            const bend = Math.hypot(mine.x - other.x, mine.y - other.y) * 0.22;

            return 'M' + [mine.x, mine.y] + 'Q' + [(mine.x + other.x) / 2, (mine.y + other.y) / 2 - bend] + ' ' + [other.x, other.y];
        }).attr('fill', 'none').attr('stroke', style('--at-sel')).attr('stroke-opacity', 0.75).attr('stroke-width', (d) => Math.min(10, 1 + Math.sqrt(d[1]))).attr('vector-effect', 'non-scaling-stroke');

        const dots = root.select('.x-atlas-dots').selectAll('circle').data(drawn, (d) => d.id).join((enter) => enter.append('circle').attr('class', 'x-atlas-b').attr('role', 'button').attr('data-country', (d) => d.id))
            .order().attr('cx', (d) => d.x).attr('cy', (d) => d.y).attr('aria-pressed', (d) => String(d.id === me))
            .attr('fill', (d) => style(d.id === me ? '--at-sel' : d.works ? '--at-mark' : '--at-grey')).attr('stroke', (d) => (d.works || d.id === me ? '#fff' : style('--at-rim'))).attr('stroke-width', 1.5).attr('vector-effect', 'non-scaling-stroke')
            .attr('fill-opacity', (d) => (mine && d.id !== me && !together.has(d.id) ? 0.25 : 0.85));
        const joint = (d) => (mine && together.has(d.id) ? number(together.get(d.id)) + ' together with ' + mine.name : '');
        const matches = (d) => (narrowed ? number(d.works) + ' of ' + count(d.all) + (d.works === 1 ? ' matches' : ' match') : count(d.all));
        manyDots(dots, mine ? me : drawn[0]?.id, (d) => [d.name, matches(d), joint(d)].filter(Boolean).join(', '), (d) => choose({ country: d.id === me ? -1 : d.id }),
            (event, d) => tip(event, d.name, matches(d), joint(d)));

        const rank = drawn.filter((d) => (mine ? d.id === me || together.has(d.id) : d.works)).sort((a, b) => (b.id === me) - (a.id === me));
        onZoom = (factor) => {
            const shrink = 1 / Math.pow(factor, 0.7);
            const size = 13 / factor;
            dots.attr('r', (d) => d.r * shrink);
            writeNames(spread(rank.map((d) => {
                const half = d.name.length * size * 0.29;
                const r = d.r * shrink;
                const inside = half < r * 0.92 && !(mine && d.id !== me && !together.has(d.id));
                const y = inside ? d.y : d.y + r + size * 0.8;

                return { id: d.id, name: d.name, inside, x: d.x, y: y + size * 0.35, box: [d.x - half, y - size * 0.7, d.x + half, y + size * 0.7] };
            }), 12 + factor * 10, factor), size);
        };
        onZoom(d3.zoomTransform(svg.node()).k);

        head([[mine ? mine.name : 'Where the authors work', null]], !mine ? 'The circle grows with the number of works. Click a country to see its topics, people and partners.'
            : together.size === 1 ? 'The line shows the country it publishes with' + (narrowed ? ' in these works.' : '.') : together.size ? 'Lines show the ' + together.size + ' countries it publishes with' + (narrowed ? ' in these works.' : '.')
                : narrowed ? 'No joint work with another country matches your filters.' : 'No joint work with another country yet.');
        zoomKey('The country is known for ' + Math.round(meta.counts.with_country / Math.max(1, meta.counts.works) * 100) + '% of the works');
    }

    // ---------- what is missing ----------

    // The three tables: the choice that a column stands for, its columns, and the columns a work belongs to.
    const COUNTRIES_SHOWN = 12;
    const TABLES = {
        method: { title: 'Topics by method', columns: () => meta.methods.map((method) => method[2]), of: (work) => (work[METHOD] < 0 ? [] : [work[METHOD]]) },
        country: { title: 'Topics by country', columns: () => meta.countries.slice(0, COUNTRIES_SHOWN).map((country) => country[1]), of: (work) => work[COUNTRIES].filter((at) => at < COUNTRIES_SHOWN) },
        second: { title: 'Topics by second topic', columns: () => meta.topics.map((topic) => topic[2]), of: (work) => work[TOPICS] },
    };
    let lastGap = '';

    /**
     * How many works each pair has, and how many it would have if every topic were spread over the columns like all works
     * together. Less than half of that is a gap, when at least 8 could be expected.
     */
    function pairs() {
        const { columns, of } = TABLES[state.table];
        const names = columns();
        const cells = meta.topics.map(() => names.map(() => 0));
        for (const at of chosen('all')) {
            for (const column of of(works[at])) {
                for (const topic of works[at][TOPICS]) {
                    if (state.table !== 'second' || topic !== column) {
                        cells[topic][column]++;
                    }
                }
            }
        }
        const rows = cells.map((row) => d3.sum(row));
        const all = d3.sum(rows) || 1;
        const sums = names.map((_, column) => d3.sum(cells, (row) => row[column]));
        const even = (topic, column) => rows[topic] * sums[column] / all;
        const isGap = (topic, column) => !(state.table === 'second' && topic === column) && even(topic, column) >= 8 && cells[topic][column] < even(topic, column) / 2;

        return { names, cells, rows, even, isGap };
    }

    function sceneGaps() {
        fresh('gaps');
        const { names, cells, rows, isGap } = pairs();
        const most = names.map((_, column) => Math.max(1, ...cells.map((row) => row[column])));
        const mix = d3.interpolateLab(style('--at-ring'), style('--at-grey'));
        const order = d3.range(meta.topics.length).sort((a, b) => rows[b] - rows[a] || a - b);
        const chosenCell = (topic, column) => state.topic === topic && state[state.table] === column;
        let stop = null;
        const cell = (topic, column) => {
            if (state.table === 'second' && topic === column) {
                return el('td', {});
            }
            const works = cells[topic][column];
            const gap = isGap(topic, column);
            const name = meta.topics[topic][2] + ', ' + names[column] + ': ' + count(works) + (gap ? ', a gap' : '');
            const button = el('button', {
                type: 'button', tabindex: -1, 'data-cell': topic + '-' + column, 'aria-label': name, 'aria-pressed': String(chosenCell(topic, column)), class: gap ? 'x-gap' : '',
                click: () => choose({ ...FREE, topic, [state.table]: column }),
                pointermove: (event) => event.pointerType === 'mouse' && tip(event, name),
                pointerleave: hideTip,
            }, number(works));
            if (!gap) {
                button.style.background = mix(Math.sqrt(works / most[column]));
            }
            stop = !stop || chosenCell(topic, column) ? button : stop;

            return el('td', {}, button);
        };
        const table = el('table', { role: 'grid', 'aria-label': TABLES[state.table].title, keydown: moveInTable },
            el('thead', {}, el('tr', {}, el('td', {}), names.map((name) => el('th', { scope: 'col' }, name)))),
            el('tbody', {}, order.map((topic) => el('tr', {}, el('th', { scope: 'row' }, meta.topics[topic][2]), names.map((_, column) => cell(topic, column))))));
        stop?.setAttribute('tabindex', 0);
        const some = order.some((topic) => names.some((_, column) => isGap(topic, column)));
        // The new table stands where the old one was scrolled to, so that a clicked cell does not run away.
        const before = $('atlas-gaps').querySelector('[data-table="' + state.table + '"]');
        const place = before ? [before.scrollLeft, before.scrollTop] : [0, 0];
        const sheet = el('div', { class: 'x-atlas-table', 'data-table': state.table }, table);
        $('atlas-gaps').replaceChildren(
            el('div', { class: 'x-atlas-tables' },
                Object.entries(TABLES).map(([name, { title }]) => el('button', {
                    type: 'button', id: 'atlas-table-' + name, class: 'x-chip', 'aria-pressed': String(name === state.table), click: () => choose({ ...FREE, table: name }),
                }, title)),
                some ? el('button', { type: 'button', id: 'atlas-luck', class: 'btn btn-primary x-btn-sm', click: anyGap }, 'Surprise me with a gap') : null),
            sheet);
        [sheet.scrollLeft, sheet.scrollTop] = place;
        head([['Where research is thin', null]], 'Numbers are works. A purple cell with ▽ marks a gap: less than half of what an even mix would give. Click any cell.');
        $('atlas-key').replaceChildren(el('span', {}, some ? 'Not every gap is worth filling. Some combinations simply make little sense.' : 'No combination counts as a gap here. There are too few works to say so.'));
    }

    /** One stop for the Tab key, the arrows go from cell to cell. */
    function moveInTable(event) {
        const step = { ArrowRight: [1, 0], ArrowLeft: [-1, 0], ArrowDown: [0, 1], ArrowUp: [0, -1] }[event.key];
        const here = event.target.closest('td');
        if (!step || !here || event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }
        event.preventDefault();
        const rows = [...event.currentTarget.tBodies[0].rows];
        let column = here.cellIndex;
        let row = rows.indexOf(here.parentNode);
        let next = null;
        do {
            // The empty cells of a topic with itself are passed over.
            column += step[0];
            row += step[1];
            next = rows[row]?.cells[column];
        } while (next && next.tagName === 'TD' && !next.firstChild);
        const button = next?.querySelector('button');
        if (button) {
            event.target.setAttribute('tabindex', -1);
            button.setAttribute('tabindex', 0);
            button.focus();
            button.scrollIntoView({ block: 'nearest', inline: 'center' });
        }
    }

    /** One of the 24 widest gaps, another one each time. */
    function anyGap() {
        const { names, cells, even, isGap } = pairs();
        const gaps = [];
        cells.forEach((row, topic) => names.forEach((_, column) => {
            // A pair of topics stands in the table twice.
            if (isGap(topic, column) && (state.table !== 'second' || topic < column)) {
                gaps.push({ topic, column, name: topic + '-' + column, missing: even(topic, column) - row[column] });
            }
        }));
        const widest = gaps.sort((a, b) => b.missing - a.missing).slice(0, 24);
        const others = widest.filter((gap) => widest.length === 1 || gap.name !== lastGap);
        if (!others.length) {
            return;
        }
        const gap = others[Math.floor(Math.random() * others.length)];
        lastGap = gap.name;
        choose({ ...FREE, topic: gap.topic, [state.table]: gap.column });
        $('atlas-gaps').querySelector('[data-cell="' + gap.name + '"]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }

    /** What the chosen cell means, and who has worked on both sides of it. */
    function gapPanel() {
        const column = state[state.table];
        if (state.view !== 'gaps' || state.topic < 0 || column < 0 || (state.table === 'second' && column === state.topic)) {
            return null;
        }
        const { names, cells, even, isGap } = pairs();
        if (column >= names.length) {
            return null;
        }
        const number2 = cells[state.topic][column];
        const gap = isGap(state.topic, column);
        const how = { method: () => meta.methods[column][3], country: () => 'in ' + names[column], second: () => 'together with “' + names[column] + '”' }[state.table]();
        const base = chosen('all');
        const here = top(tally(base.filter((at) => works[at][TOPICS].includes(state.topic)), PEOPLE), 40).map(([person]) => person);
        const there = tally(base.filter((at) => TABLES[state.table].of(works[at]).includes(column)), PEOPLE);
        const both = here.filter((person) => there.has(person)).slice(0, 4);

        return el('div', { class: 'x-atlas-gapnote' },
            kindOf(gap ? 'A gap' : 'No gap'),
            el('p', {}, el('b', {}, meta.topics[state.topic][2]), ', studied ' + how + ': ' + (gap ? 'only ' + count(number2) + '. An even mix would give about ' + number(Math.round(even(state.topic, column))) + '.'
                : count(number2) + (even(state.topic, column) < 8 ? '. Too few works to call it a gap.' : ', about as many as you would expect or more.'))),
            both.length ? el('h4', {}, gap ? 'They know both sides' : 'Active here') : null,
            both.length ? el('div', { class: 'x-chips' }, both.map((person) => el('button', { type: 'button', class: 'x-chip', click: () => choose({ ...FREE, view: 'people', person }) }, nameOf.person(person)))) : null);
    }

    // ---------- the years ----------

    let playing = 0;
    let scales = null;
    const lastYear = () => meta.years[1];
    const firstBar = () => Math.max(meta.years[0], Math.min(FIRST_BAR, lastYear()));

    /** The bars. With filters only the works that match them, whatever the years. */
    function years() {
        $('atlas-time').hidden = !meta.years;
        if (!meta.years) {
            return;
        }
        const w = $('atlas-years').clientWidth, h = $('atlas-years').clientHeight;
        const list = d3.range(firstBar(), lastYear() + 1);
        const found = new Map();
        for (const at of chosen('years')) {
            found.set(works[at][YEAR], (found.get(works[at][YEAR]) || 0) + 1);
        }
        const x = d3.scaleBand(list, [0, w]).padding(0.15);
        const y = d3.scaleLinear([0, Math.max(1, ...list.map((year) => found.get(year) || 0))], [0, h - 20]);
        const inside = (year) => year >= state.from && (!state.to || year <= state.to);
        const area = d3.select('#atlas-years').attr('viewBox', '0 0 ' + w + ' ' + h);
        area.selectAll('.x-atlas-year').data(list).join('rect').attr('class', 'x-atlas-year').attr('x', (year) => x(year)).attr('width', x.bandwidth()).attr('rx', 2)
            .attr('y', (year) => h - 20 - y(found.get(year) || 0)).attr('height', (year) => y(found.get(year) || 0)).attr('fill', (year) => style(inside(year) ? '--at-mark' : '--at-grey')).attr('stroke', (year) => (inside(year) ? null : style('--at-rim')));
        area.selectAll('text').data(list.filter((year) => year % 5 === 0)).join('text').attr('text-anchor', (year) => (year === list[0] ? 'start' : 'middle'))
            .attr('x', (year) => (year === list[0] ? 0 : x(year) + x.bandwidth() / 2)).attr('y', h - 4).text((year) => year);
        scales = { x, h };
        for (const [id, value] of [['atlas-from', state.from || meta.years[0]], ['atlas-to', state.to || lastYear()]]) {
            Object.assign($(id), { min: meta.years[0], max: lastYear(), value });
        }
        $('atlas-allyears').hidden = !(state.from || state.to);
    }

    /** The first and the last year there is mean "open", so that works without a year stay in. */
    function chooseYears(a, b) {
        const [first, last] = a <= b ? [a, b] : [b, a];
        choose({ from: first <= meta.years[0] ? 0 : first, to: last >= lastYear() ? 0 : last });
    }

    function stopPlaying() {
        const played = playing;
        clearInterval(playing);
        playing = 0;
        $('atlas-play').textContent = 'Play the years';
        if (played) {
            announce();
        }
    }

    function startYears() {
        const play = $('atlas-play');
        const area = $('atlas-years');
        const mark = d3.select(area).append('rect').attr('class', 'x-atlas-span').attr('y', 0).attr('visibility', 'hidden');
        let drag = null;
        const yearAt = (event) => {
            const list = scales.x.domain();

            return list[Math.max(0, Math.min(list.length - 1, Math.floor((event.clientX - area.getBoundingClientRect().left) / scales.x.step())))];
        };
        const show = () => {
            const [a, b] = drag ? d3.extent(drag) : [0, 0];
            mark.attr('visibility', drag ? 'visible' : 'hidden');
            if (drag) {
                mark.raise().attr('x', scales.x(a)).attr('width', scales.x(b) + scales.x.bandwidth() - scales.x(a)).attr('height', scales.h - 20);
            }
        };
        area.addEventListener('pointerdown', (event) => {
            if (!event.button && event.isPrimary) {
                area.setPointerCapture(event.pointerId);
                drag = [yearAt(event), yearAt(event)];
                show();
            }
        });
        area.addEventListener('pointermove', (event) => {
            if (drag && event.isPrimary) {
                drag[1] = yearAt(event);
                show();
            }
        });
        area.addEventListener('pointerup', (event) => {
            if (!drag || !event.isPrimary) {
                return;
            }
            const [a, b] = d3.extent(drag);
            drag = null;
            show();
            if (a !== b) {
                // From the first bar on means everything before it too.
                chooseYears(a === firstBar() ? meta.years[0] : a, b);
            } else {
                const again = state.from === a && state.to === a;
                choose(again ? { from: 0, to: 0 } : { from: a, to: a });
            }
        });
        // The finger went up or down: the browser scrolls the page instead.
        area.addEventListener('pointercancel', () => {
            drag = null;
            show();
        });

        for (const id of ['atlas-from', 'atlas-to']) {
            $(id).addEventListener('change', () => {
                const read = (field, empty) => Math.max(meta.years[0], Math.min(lastYear(), Math.round(Number($(field).value)) || empty));
                const from = read('atlas-from', meta.years[0]);
                const to = read('atlas-to', lastYear());
                // A field that passes the other one takes it along.
                chooseYears(id === 'atlas-to' ? Math.min(from, to) : from, id === 'atlas-from' ? Math.max(from, to) : to);
            });
        }
        $('atlas-allyears').addEventListener('click', () => {
            choose({ from: 0, to: 0 });
            $('atlas-from').focus({ preventScroll: true });
        });

        play.addEventListener('click', () => {
            if (playing) {
                stopPlaying();

                return;
            }
            let year = state.to && !state.from ? state.to : firstBar() - 1;
            const show = chain();
            const step = () => {
                year++;
                show({ from: 0, to: year >= lastYear() ? 0 : year });
                if (year >= lastYear()) {
                    stopPlaying();
                }
            };
            playing = setInterval(step, calm ? 1200 : 850);
            play.textContent = 'Pause';
            step();
        });
        // Whatever somebody does elsewhere on the page ends it.
        ['pointerdown', 'keydown', 'focusin'].forEach((name) => document.addEventListener(name, (event) => {
            if (playing && !play.contains(event.target)) {
                stopPlaying();
            }
        }, true));
    }

    // ---------- the search ----------

    const texts = [];

    /** What the search looks through: title, author line, venue, and the names of the people and the themes. */
    function searchText(at) {
        const work = works[at];
        texts[at] ??= plain([work[TITLE], work[AUTHORS], work[VENUE], ...work[PEOPLE].map(nameOf.person), ...work[THEMES].map(nameOf.theme)].join(' '));

        return texts[at];
    }

    /** A theme that belongs to no topic opens inside the topic it is met with most. */
    function intoTheme(theme) {
        const own = meta.themes[theme][2];

        return { view: 'topics', theme, topic: own >= 0 ? own : top(tally([...works.keys()].filter((at) => works[at][THEMES].includes(theme)), TOPICS), 1)[0]?.[0] ?? -1 };
    }

    /** The search stays in the browser: nothing is sent while somebody types, nor afterwards. */
    function startSearch() {
        const field = $('atlas-q');
        const list = $('atlas-found');
        const used = tally(works.keys(), THEMES);
        let options = [];
        let active = -1;

        const close = () => {
            list.hidden = true;
            active = -1;
            field.setAttribute('aria-expanded', 'false');
            field.removeAttribute('aria-activedescendant');
        };
        const mark = (at) => {
            active = at;
            [...list.children].forEach((option, other) => option.setAttribute('aria-selected', String(other === at)));
            if (at >= 0) {
                field.setAttribute('aria-activedescendant', 'atlas-found-' + at);
                list.children[at].scrollIntoView({ block: 'nearest' });
            } else {
                field.removeAttribute('aria-activedescendant');
            }
        };
        const open = (option) => {
            field.value = '';
            close();
            // A search starts anew. Only "Reviewed works only" stays, and the numbers of the list know it.
            choose({ ...EVERYTHING, reviewed: state.reviewed, ...option.change });
            // On a phone the keyboard would cover the answer.
            field.blur();
            $('atlas-crumb').focus({ preventScroll: true });
        };
        const suggest = () => {
            const typed = field.value.trim();
            const wanted = plain(typed).replace(/[\s-]+/g, ' ');
            if (wanted.length < 2) {
                close();

                return;
            }
            // The beginning of any word counts.
            const begins = (name) => plain(name).split(/[\s-]+/).some((_, at, words) => words.slice(at).join(' ').startsWith(wanted));
            const some = (names, most, kindOfOption, change) => names.map((name, at) => ({ name, at })).filter(({ name }) => name && begins(name)).slice(0, most)
                .map(({ name, at }) => ({ name, kind: kindOfOption(at), change: change(at) }));
            const words = plain(typed).split(/[\s,]+/).filter(Boolean);
            const found = works.reduce((sum, _, at) => sum + ((!state.reviewed || works[at][REVIEWED]) && words.every((word) => searchText(at).includes(word)) ? 1 : 0), 0);
            options = [
                ...some(meta.topics.map((topic) => topic[2]), 3, () => 'Topic', (topic) => ({ view: 'topics', topic })),
                ...some(meta.themes.map((theme, at) => (used.has(at) ? theme[1] : '')), 5, () => 'Theme', intoTheme),
                // The institution tells two people of one name apart.
                ...some(meta.people.map((person) => person[0]), 6, (at) => ['Person', meta.people[at][1]].filter(Boolean).join(', '), (person) => ({ view: 'people', person })),
                ...some(meta.countries.map((country) => country[1]), 3, () => 'Country', (country) => ({ view: 'world', country })),
                { name: '“' + typed + '” in titles, names and keywords', kind: count(found), change: { view: state.view === 'gaps' ? 'topics' : state.view, query: typed } },
            ];
            list.replaceChildren(...options.map((option, at) => el('li', {
                role: 'option', id: 'atlas-found-' + at, 'aria-selected': 'false', click: () => open(option),
                // The field keeps the focus until the click has arrived.
                pointerdown: (event) => event.preventDefault(), mousedown: (event) => event.preventDefault(),
            }, el('span', {}, option.name), el('small', {}, option.kind))));
            list.hidden = false;
            field.setAttribute('aria-expanded', 'true');
            mark(-1);
        };

        field.addEventListener('input', suggest);
        field.addEventListener('focus', suggest);
        field.addEventListener('blur', close);
        field.addEventListener('keydown', (event) => {
            // 229: Safari says so when Enter ends the input of Japanese or Chinese.
            if (event.isComposing || event.keyCode === 229) {
                return;
            }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (list.hidden) {
                    suggest();
                }
                if (!list.hidden) {
                    const down = event.key === 'ArrowDown';
                    mark(active < 0 ? (down ? 0 : options.length - 1) : (active + (down ? 1 : -1) + options.length) % options.length);
                }
            } else if (event.key === 'Enter') {
                event.preventDefault();
                if (list.hidden) {
                    suggest();
                }
                if (!list.hidden) {
                    // Without a choice: the name that was typed in full, or else the words.
                    const same = options.findIndex((option) => plain(option.name) === plain(field.value.trim()));
                    open(options[active >= 0 ? active : same >= 0 ? same : options.length - 1]);
                }
            } else if (event.key === 'Escape' && !list.hidden) {
                // The first one closes the list, the next one empties the field.
                event.preventDefault();
                close();
            }
        });
    }

    // ---------- the tour ----------

    function startTour() {
        const button = $('atlas-tour');
        const guide = $('atlas-guide');
        const mind = meta.topics.findIndex(([name]) => name === 'mental-health');
        const stops = [
            ['Topics come first', 'Every circle is a topic. Big circles hold many works. The color shows how new the research is. Point at one to see its closest relatives.', { view: 'topics' }],
            ['Go inside', 'A click opens a topic. This is mental health, with its themes. The next click leads to the single works.', { view: 'topics', topic: mind }],
            ['Follow the people', 'Lines connect people who publish together. The filter stays on, so you now see who works on mental health.', { view: 'people', topic: mind }],
            ['Look around the world', 'The same works by country. Pick a country and its partners light up.', { view: 'world', topic: mind }],
            ['Find a gap', 'Purple cells with ▽ are combinations that few people have studied. The button suggests one to you.', { view: 'gaps', table: 'method' }],
            ['Travel in time', 'Drag across the bars to choose years, or play them and watch the field grow. Your turn.', { view: 'topics' }],
        ];
        let show = null;
        const end = () => {
            guide.hidden = true;
            show({ ...EVERYTHING, view: 'topics' });
            button.focus();
        };
        const go = (at) => {
            const [title, text, change] = stops[at];
            const last = at === stops.length - 1;
            show({ ...EVERYTHING, ...change });
            const next = el('button', { type: 'button', class: 'btn btn-primary x-btn-sm', 'aria-describedby': 'atlas-guide-title atlas-guide-text', click: () => (last ? end() : go(at + 1)) }, last ? 'Start exploring' : 'Next');
            guide.replaceChildren(
                kindOf('Step ' + (at + 1) + ' of ' + stops.length),
                el('h3', { id: 'atlas-guide-title' }, title),
                el('p', { id: 'atlas-guide-text' }, text),
                el('div', {},
                    el('button', { type: 'button', class: 'btn btn-outline x-btn-sm', click: end }, 'Close'),
                    at ? el('button', { type: 'button', class: 'btn btn-outline x-btn-sm', click: () => go(at - 1) }, 'Back') : null, next));
            guide.hidden = false;
            next.focus({ preventScroll: true });
            // On a phone the drawing would lie under the box.
            $(phone.matches ? 'atlas-crumb' : 'atlas').scrollIntoView({ block: 'start', behavior: calm ? 'auto' : 'smooth' });
            if (last && !calm && meta.years) {
                $('atlas-play').click();
            }
        };
        button.hidden = false;
        button.addEventListener('click', () => {
            show = chain();
            go(0);
        });
        document.addEventListener('keydown', (event) => {
            // The list of the search closes first.
            if (event.key === 'Escape' && !guide.hidden && !event.defaultPrevented) {
                end();
            }
        });
    }

    // ---------- addresses: every view can be shared, and the Back button of the browser works ----------

    const VIEWS = Object.keys(QUESTIONS);
    let written = '';

    /** The same form as in the pre-alpha, so that its links keep working. */
    function address() {
        const { view, topic, theme, country, person } = state;

        return person >= 0 ? 'person-' + meta.people[person][4] : theme >= 0 ? 'theme-' + meta.themes[theme][0] : country >= 0 ? 'country-' + meta.countries[country][0].toLowerCase()
            : topic >= 0 ? 'topic-' + meta.topics[topic][0] : view === 'topics' ? '' : view;
    }

    /** What an address asks for. Null when it is none of the atlas, for example "#about-the-data". Something unknown leads to its question, without a word. */
    function asked(hash) {
        if (hash === '' || VIEWS.includes(hash)) {
            return { view: hash || 'topics' };
        }
        const [, name, wanted] = /^(topic|theme|country|person)-(.*)$/.exec(hash) || [];
        // The pre-alpha made its addresses from the names, and wrote letters like "Ø" as "-".
        const old = (text) => bare(text).replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
        const find = (list, key, ...names) => {
            const at = list.findIndex((entry) => String(entry[key]).toLowerCase() === wanted);

            // "-2" stands for a namesake: the plain address may belong to somebody who is not public any more.
            return at >= 0 || wanted === '' ? at : list.findIndex((entry) => (name !== 'person' || !/-\d+$/.test(entry[key])) && names.some((place) => old(entry[place]) === wanted));
        };
        if (name === 'topic') {
            return { view: 'topics', topic: find(meta.topics, 0, 2, 1) };
        }
        if (name === 'theme') {
            const theme = Object.hasOwn(meta.earlier, wanted) ? meta.earlier[wanted] : find(meta.themes, 0, 1);

            return theme >= 0 ? intoTheme(theme) : { view: 'topics' };
        }
        if (name === 'country') {
            return { view: 'world', country: find(meta.countries, 0) };
        }

        return name === 'person' ? { view: 'people', person: find(meta.people, 4, 0) } : null;
    }

    const page = () => window.location.pathname + window.location.search;
    // The places of works and people are those of one build and one script. After the next one only the address counts.
    const BUILD = box.dataset.works + ' ' + SCRIPT;
    const kept = () => ({ atlas: { ...state, shown: SHOWN }, build: BUILD });

    function remember(quiet) {
        const now = JSON.stringify(kept());
        if (now !== written) {
            written = now;
            window.history[quiet ? 'replaceState' : 'pushState'](kept(), '', address() ? '#' + address() : page());
        }
    }

    /** For things that change the view many times: together they make one step for the Back button, unless somebody else changed it between. */
    function chain() {
        let own = null;

        return (change) => {
            const before = written;
            choose(change, own !== null && own === written);
            own = written !== before ? written : own;
        };
    }

    /** Takes over what the browser kept for this entry, or else what the address says. */
    function arrive(entry) {
        const hash = window.location.hash.slice(1);
        if (entry?.atlas && entry.build === BUILD) {
            Object.assign(state, entry.atlas);
            written = JSON.stringify(kept());

            return true;
        }
        let wanted = null;
        try {
            wanted = asked(decodeURIComponent(hash));
        } catch {
            // Not an address at all.
        }
        if (!wanted) {
            return false;
        }
        Object.assign(state, EVERYTHING, wanted);
        remember(true);

        return true;
    }

    function startAddresses() {
        arrive(window.history.state);
        window.addEventListener('popstate', (event) => {
            stopPlaying();
            if (arrive(event.state)) {
                keepFocus(() => {
                    // The tour speaks of another view.
                    $('atlas-guide').hidden = true;
                    draw();
                });
            }
        });
    }

    // ---------- the small box at the mouse ----------

    function tip(event, title, ...below) {
        const node = $('atlas-tip');
        node.replaceChildren(el('b', {}, title), ...below.filter(Boolean).map((line) => el('small', {}, line)));
        node.style.opacity = 1;
        const size = node.getBoundingClientRect();
        node.style.left = Math.max(8, Math.min(window.innerWidth - size.width - 8, event.clientX + 14)) + 'px';
        node.style.top = (event.clientY + 18 + size.height > window.innerHeight ? Math.max(8, event.clientY - size.height - 12) : event.clientY + 18) + 'px';
    }

    function hideTip() {
        $('atlas-tip').style.opacity = 0;
    }

    const workTip = (event, at) => tip(event, works[at][TITLE], byline(at));
    const byline = (at, venue) => [works[at][AUTHORS], works[at][YEAR] || 'no year', venue ? works[at][VENUE] : ''].filter(Boolean).join(', ');

    // ---------- the panel ----------

    const kindOf = (text) => el('p', { class: 'x-small x-muted' }, text);
    const row = (at) => el('button', { type: 'button', class: 'x-atlas-w', click: () => openWork(at) }, works[at][TITLE],
        el('small', {}, byline(at, true) + (works[at][CITED] ? '. Cited ' + number(works[at][CITED]) + (works[at][CITED] === 1 ? ' time' : ' times') : '')));

    function panel() {
        $('atlas-panel').replaceChildren(...(state.work >= 0 ? workPanel(state.work) : listPanel()));
    }

    /** Rows with a bar: people, topics, themes or countries that narrow the atlas when they are pressed. */
    function bars(title, found, kindOfRow, below) {
        const most = found[0]?.[1] || 1;
        const gaps = state.view === 'gaps';
        const press = {
            person: (at) => choose({ ...(gaps ? FREE : state.person >= 0 ? { topic: -1, theme: -1 } : {}), person: at, view: state.view === 'topics' || gaps ? 'people' : state.view }),
            topic: (at) => choose({ topic: at, theme: -1, view: gaps ? 'topics' : state.view }),
            theme: (at) => choose({ theme: at, view: gaps ? 'topics' : state.view }),
            country: (at) => choose({ country: at }),
        }[kindOfRow];

        return found.length ? [el('h4', {}, title), ...found.map(([at, works]) => {
            const bar = el('i', {});
            bar.style.width = Math.max(2, works / most * 100) + '%';

            return el('button', { type: 'button', class: 'x-atlas-row', click: () => press(at) },
                el('span', {}, nameOf[kindOfRow](at), below?.(at) ? el('small', {}, below(at)) : null), el('span', {}, number(works)), bar);
        })] : [];
    }

    /** What a work is connected with, as small buttons. Each starts anew from what was pressed. */
    function tags(title, list, name, change) {
        return list.length ? [el('h4', {}, title), el('div', { class: 'x-chips' }, list.map((at) => el('button', { type: 'button', class: 'x-chip', click: () => choose({ ...FREE, ...change(at) }) }, nameOf[name](at))))] : [];
    }

    function listPanel() {
        const list = chosen().sort(state.sort === 'cited' ? byCitations : (a, b) => works[b][YEAR] - works[a][YEAR] || byCitations(a, b));
        const topic = meta.topics[state.topic];
        const theme = meta.themes[state.theme];
        const person = meta.people[state.person];
        const country = meta.countries[state.country];
        const method = meta.methods[state.method];
        const second = meta.topics[state.second];
        const free = !topic && !theme && !person && !country && !method && !second && !state.query;
        const begin = free && state.view === 'topics';
        const [sort, name] = person ? ['Person', person[0]] : theme ? ['Theme', theme[1]] : topic ? ['Topic', topic[1]] : country ? ['Country', country[1]] : method ? ['Method', method[1]] : second ? ['Topic', second[1]] : state.query ? ['Search', '“' + state.query + '”']
            : begin ? ['Start here', 'What do you want to know?'] : ['Overview', QUESTIONS[state.view]];
        const inYears = yearWords();
        const more = Math.min(20, list.length - state.shown);
        const institution = (at) => meta.people[at][1];

        return [
            kindOf(sort),
            el('h3', { tabindex: -1 }, name),
            person ? (person[1] ? el('p', {}, person[1]) : null) : topic && !theme ? el('p', {}, topic[3]) : null,
            begin ? el('div', { class: 'x-atlas-start' }, starts().map(([title, below, change]) => el('button', { type: 'button', click: change }, title, el('small', {}, below)))) : null,
            el('p', {}, el('span', { class: 'x-atlas-num' }, number(list.length)), (list.length === 1 ? ' work' : ' works')
                + (inYears ? (/^\d/.test(inYears) ? (state.from === state.to ? ' in ' : ' from ') + inYears : ' ' + inYears.toLowerCase()) : list.length > 4 ? ', ' + Math.round(newShare(list) * 100) + '% since ' + recent : '')),
            person ? el('p', { class: 'x-small x-muted' }, 'Something is wrong, or you do not want to be listed? ', el('a', { href: '/atlas/report?person=' + person[4] }, 'Report a problem')) : null,
            plainPage(),
            gapPanel(),
            list.length ? null : el('p', {}, 'Nothing matches all of this. Remove one of the filters above.'),
            ...bars('Publishes with', top(coauthors(state.person), 6), 'person', institution),
            ...(country && !person ? bars('Publishes with', top(tally(list, COUNTRIES), 7).filter(([at]) => at !== state.country).slice(0, 6), 'country') : []),
            ...(free || topic ? [] : bars('Main topics', top(tally(list, TOPICS), 6), 'topic')),
            ...(topic && !theme && state.view !== 'topics' ? bars('Main themes', top(tally(list, THEMES), 6), 'theme') : []),
            ...(person ? [] : bars('Most works by', top(tally(list, PEOPLE), 6), 'person', institution)),
            ...(country ? [] : bars('Countries', top(tally(list, COUNTRIES), 5), 'country')),
            ...(list.length ? [
                el('div', { class: 'x-atlas-sort' }, el('h4', {}, 'Works'), el('select', { id: 'atlas-sort', class: 'x-input', 'aria-label': 'Sort works', change: (event) => {
                    Object.assign(state, { sort: event.target.value, shown: SHOWN });
                    panelAgain();
                } }, [['cited', 'Most cited'], ['newest', 'Newest']].map(([value, name]) => el('option', { value, ...(value === state.sort ? { selected: '' } : {}) }, name)))),
                ...list.slice(0, state.shown).map(row),
                el('div', { class: 'x-atlas-acts' },
                    more > 0 ? el('button', { type: 'button', class: 'btn btn-outline x-btn-sm', click: () => {
                        const first = state.shown;
                        state.shown += 20;
                        panelAgain();
                        $('atlas-panel').querySelectorAll('.x-atlas-w')[first].focus({ preventScroll: true });
                    } }, 'Show more') : null,
                    el('button', { type: 'button', class: 'btn btn-outline x-btn-sm', click: (event) => copy(event.target, list.slice(0, COPIED).map(reference).join('\n')) },
                        'Copy ' + (list.length > COPIED ? 'first ' + COPIED : 'all') + ' as references')),
            ] : []),
            meta.counts.reviewed && meta.counts.reviewed < meta.counts.works ? el('label', { class: 'x-atlas-check' },
                el('input', { type: 'checkbox', id: 'atlas-reviewed', ...(state.reviewed ? { checked: '' } : {}), change: (event) => choose({ reviewed: event.target.checked }) }), 'Reviewed works only') : null,
        ].filter(Boolean);
    }

    /** The same without a drawing, for a person, a topic, a theme, a country or the gaps. */
    function plainPage() {
        const { person, theme, topic, country, view } = state;
        const path = person >= 0 ? 'people/' + meta.people[person][4] : theme >= 0 ? 'themes/' + meta.themes[theme][0] : topic >= 0 && view !== 'gaps' ? 'topics/' + meta.topics[topic][0]
            : view === 'gaps' ? 'gaps' + { method: '', country: '?by=country', second: '?by=topic' }[state.table] : country >= 0 ? 'countries/' + meta.countries[country][0].toLowerCase() : '';

        return path ? el('p', { class: 'x-small' }, el('a', { href: '/atlas/' + path }, person >= 0 ? 'Open the page of this person' : view === 'gaps' ? 'Read the tables as a page' : 'Read this as a page')) : null;
    }

    /** The panel anew, scrolled to where it was. */
    function panelAgain() {
        const place = $('atlas-panel').scrollTop;
        keepFocus(panel);
        $('atlas-panel').scrollTop = place;
    }

    /** Four ways to begin. One whose topic or country has no work is left out. */
    function starts() {
        const theme = meta.themes.findIndex(([name]) => name === 'burnout');
        const law = meta.topics.findIndex(([name]) => name === 'law-and-regulation');
        const country = meta.countries.findIndex(([code]) => code === 'ID');

        return [
            theme >= 0 && meta.themes[theme][2] >= 0 && works.some((work) => work[THEMES].includes(theme)) ? ['Burnout among players', 'Jump into one theme', () => choose({ topic: meta.themes[theme][2], theme })] : null,
            law >= 0 && meta.topics[law][4] ? ['Who works on law?', 'See the network of people', () => choose({ view: 'people', topic: law })] : null,
            country >= 0 ? ['Research from Indonesia', 'Topics, people and partners', () => choose({ view: 'world', country })] : null,
            ['Show me a gap', 'A question hardly anyone has asked', () => {
                choose({ ...FREE, view: 'gaps', table: 'method' });
                anyGap();
            }],
        ].filter(Boolean);
    }

    const source = (at) => (works[at][DOI] ? 'https://doi.org/' + works[at][DOI].split('/').map(encodeURIComponent).join('/') : '');

    /** One work as a line of text. Without a DOI it leads to the page here. */
    function reference(at) {
        const work = works[at];
        const ended = (text) => text.replace(/\s+/g, ' ').trim().replace(/[^.?!…]$/, '$&.');

        return (work[AUTHORS] || 'No author') + ' (' + (work[YEAR] || 'n.d.') + '). ' + ended(work[TITLE]) + (work[VENUE] ? ' ' + ended(work[VENUE]) : '') + ' ' + (source(at) || window.location.origin + work[ADDRESS]);
    }

    async function copy(button, text) {
        let said = 'Copied';
        try {
            await navigator.clipboard.writeText(text);
        } catch {
            said = 'Copying is blocked here';
        }
        button.textContent = said;
        $('atlas-said').textContent = said;
    }

    function workPanel(at) {
        const work = works[at];
        const parts = [
            el('button', { type: 'button', class: 'btn btn-outline x-btn-sm', click: closeWork }, 'Back to the list'),
            kindOf(meta.types[work[TYPE]][1] + (work[YEAR] ? ', ' + work[YEAR] : '')),
            el('h3', { tabindex: -1 }, work[TITLE]),
            el('p', {}, work[AUTHORS] || 'No author recorded'),
            work[VENUE] ? el('p', { class: 'x-muted' }, work[VENUE]) : null,
            // An abstract of a conference has its page there.
            el('div', { class: 'x-atlas-acts' },
                el('a', { class: 'btn btn-primary x-btn-sm', href: work[ADDRESS] }, work[ADDRESS].startsWith('/database/') ? 'Open in the database' : 'Open the abstract'),
                source(at) ? el('a', { class: 'btn btn-outline x-btn-sm', href: source(at), target: '_blank', rel: 'noopener' }, 'Read at the source') : null,
                el('button', { type: 'button', class: 'btn btn-outline x-btn-sm', click: (event) => copy(event.target, reference(at)) }, 'Copy reference')),
            el('p', { class: 'x-small x-muted' }, (work[CITED] ? 'Cited ' + number(work[CITED]) + (work[CITED] === 1 ? ' time' : ' times') + ' worldwide. ' : '')
                + (work[OPEN] ? 'A free version is known. ' : '') + (work[REVIEWED] ? 'Reviewed.' : 'Found by machine, not yet reviewed by a person.')),
            work[ADDRESS].startsWith('/database/') ? el('p', { class: 'x-small' }, el('a', { href: '/atlas/report?work=' + work[ADDRESS].slice(10) }, 'Report a problem')) : null,
            ...tags('What it is about', work[TOPICS], 'topic', (topic) => ({ view: 'topics', topic })),
            ...tags('People', work[PEOPLE], 'person', (person) => ({ view: 'people', person })),
            ...tags('Countries', work[COUNTRIES], 'country', (country) => ({ view: 'world', country })),
        ].filter(Boolean);
        parts.push(el('div', { id: 'atlas-links' }, linkParts(at)));

        return parts;
    }

    /** The works a work is linked with. They come last, because their file is loaded last. */
    function linkParts(at) {
        const section = (title, list, limit) => (list.length ? [el('h4', {}, title), ...list.slice(0, limit).map(row),
            ...(list.length > limit ? [el('p', { class: 'x-small x-muted' }, 'and ' + number(list.length - limit) + ' more')] : [])] : []);
        if (links) {
            const citing = [];
            links.forEach((entry, other) => {
                if (entry[0].includes(at)) {
                    citing.push(other);
                }
            });

            return [...section('Builds on', [...links[at][0]].sort(byCitations), 5), ...section('Taken up by', citing.sort(byCitations), 5), ...section('Reads like', links[at][1], 4)];
        }

        return [el('p', { class: 'x-small x-muted' }, linksFailed ? 'Its links could not be loaded.' : 'Loading its links')];
    }

    start().catch(failed);
})();
