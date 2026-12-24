/*
 * The drawings of the atlas (R9-18), on the page /atlas only. Needs the platform's own copy of d3 (/vendor/d3/<version>/).
 * It reads the generated files of the build the page names (docs/DATA_MODEL.md, "The generated files"). Without scripts, or when
 * anything fails, the page keeps its list of topics. Titles and names reach the page only as text nodes, never as HTML.
 */
(function () {
    'use strict';

    const $ = (id) => document.getElementById(id);
    const box = $('atlas');
    if (!box || !window.d3) {
        return;
    }

    // The places in one work of works.json (App\Atlas\AtlasBuilder::FIELDS).
    const TITLE = 0, YEAR = 1, AUTHORS = 2, VENUE = 3, ADDRESS = 4, CITED = 6, TYPE = 7, REVIEWED = 8, OPEN = 9, TOPICS = 10, THEMES = 11;
    const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const TIME = calm ? 0 : 650;
    const MOST = 450;
    const FIRST = 2010;

    const state = { topic: -1, theme: -1, work: -1 };
    let meta, works, links = null, linksFailed = false;
    let width = 0, height = 0, kind = '', root = null, from = null, now = 0, recent = 0, color = null;

    const number = (n) => n.toLocaleString('en-US');
    const count = (n) => number(n) + (n === 1 ? ' work' : ' works');
    const style = (name) => getComputedStyle(box).getPropertyValue(name).trim();
    const byCitations = (a, b) => works[b][CITED] - works[a][CITED] || a - b;

    /** An element with text or other elements in it. Everything that is not an element becomes a text node. */
    function el(tag, attributes, ...content) {
        const node = document.createElement(tag);
        for (const [name, value] of Object.entries(attributes || {})) {
            if (name === 'click') {
                node.addEventListener('click', value);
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
        draw();
        $('atlas-load').remove();
        $('atlas-list').hidden = true;
        new ResizeObserver(() => {
            const stage = $('atlas-stage');
            if (stage.clientWidth !== width || stage.clientHeight !== height) {
                kind = '';
                from = null;
                scene();
            }
        }).observe($('atlas-stage'));
        read(box.dataset.links).then((list) => {
            links = list;
        }, () => {
            linksFailed = true;
        }).then(() => {
            if (state.work >= 0) {
                draw();
            }
        });
    }

    // ---------- what is chosen ----------

    function choose(change) {
        Object.assign(state, { work: -1 }, change);
        draw();
        // The circle that was pressed is gone: the heading takes the focus, so a keyboard stays where it was.
        $('atlas-crumb').focus({ preventScroll: true });
    }

    function openWork(at) {
        state.work = at;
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
        draw();
        const circle = $('atlas-svg').querySelector('[data-work="' + at + '"]');
        (circle || $('atlas-crumb')).focus({ preventScroll: window.innerWidth >= 1024 });
    }

    /** The works of the topic and the theme that are open. */
    function chosen() {
        const list = [];
        works.forEach((work, at) => {
            if ((state.topic < 0 || work[TOPICS].includes(state.topic)) && (state.theme < 0 || work[THEMES].includes(state.theme))) {
                list.push(at);
            }
        });

        return list;
    }

    function draw() {
        scene();
        panel();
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
        root = svg.append('g');
        kind = name;

        return true;
    }

    const shade = (part) => color(Math.max(0, Math.min(1, part)));
    const newShare = (list) => (list.length ? list.filter((at) => works[at][YEAR] >= recent).length / list.length : 0);
    const shareColor = (list) => shade((newShare(list) - 0.25) / 0.6);
    const yearColor = (at) => shade(((works[at][YEAR] || 2016) - FIRST) / (now - FIRST));

    function scene() {
        width = $('atlas-stage').clientWidth;
        height = $('atlas-stage').clientHeight;
        svg.attr('viewBox', '0 0 ' + width + ' ' + height);
        hideTip();
        if (state.topic < 0) {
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

    const shareKey = () => key('Newer research', 'darker = more of it since ' + recent);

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
            [...parts, number(circle.list.length)].forEach((line, at) => add(line, top + at * 14, at < parts.length ? 600 : 400));
        }
    }

    /** Named circles that can be opened: the topics and the themes. */
    function bubbles(circles, isNew, open, over) {
        const start = from || [width / 2, height / 2];
        const old = root.selectAll('g.x-atlas-b').data(circles, (d) => d.id);
        old.exit().remove();
        const added = old.enter().append('g').attr('class', 'x-atlas-b').attr('tabindex', 0).attr('role', 'button')
            .attr('transform', (d) => 'translate(' + (isNew ? start : [d.x, d.y]) + ')');
        added.append('circle').attr('class', 'x-atlas-o').attr('r', 0);
        added.append('g').attr('class', 'x-atlas-t');
        const all = added.merge(old).attr('aria-label', (d) => d.name + ', ' + count(d.list.length))
            .on('click', (event, d) => open(d))
            .on('keydown', (event, d) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    open(d);
                }
            })
            .on('pointermove', (event, d) => {
                if (event.pointerType === 'mouse') {
                    tip(event, d.name, count(d.list.length) + ', ' + Math.round(newShare(d.list) * 100) + '% since ' + recent, d.about);
                }
                over?.(d);
            })
            .on('focus', (event, d) => over?.(d))
            .on('pointerleave blur', () => {
                hideTip();
                over?.(null);
            });
        all.transition().duration(TIME).attr('transform', (d) => 'translate(' + d.x + ',' + d.y + ')');
        all.select('circle').attr('stroke', style('--at-edge')).attr('fill', (d) => shareColor(d.list)).transition().duration(TIME).attr('r', (d) => d.r);
        all.each(function (d) {
            label(d3.select(this).select('g'), d);
        });
    }

    function sceneTopics() {
        const isNew = fresh('topics');
        if (isNew) {
            root.append('g').attr('class', 'x-atlas-lines');
        }
        const lists = meta.topics.map(() => []);
        works.forEach((work, at) => work[TOPICS].forEach((topic) => lists[topic].push(at)));
        // The stored places keep related topics side by side; the circles grow from there until they fill the stage.
        const layout = meta.layouts[width < 620 ? 1 : 0];
        const items = meta.topics.map((topic, at) => ({
            id: at, name: topic[2], about: topic[3], list: lists[at], outside: true, size: lists[at].length,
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
        bubbles(circles, isNew, (circle) => {
            from = [circle.x, circle.y];
            choose({ topic: circle.id, theme: -1 });
        }, relatives);
        head([['What is studied?', null]], width < 620 ? 'Tap a circle to go inside.' : 'Each circle is a topic, sized by its number of works. Neighbors are related. Click a circle to go inside.');
        shareKey();
    }

    /**
     * Circles pushed apart until they fill the stage without covering each other. An item with a place starts there and is
     * drawn back to it; the others start in a spiral, the first ones in the middle.
     */
    function packed(items, gap) {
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
        const lists = new Map();
        for (const at of chosen()) {
            for (const theme of works[at][THEMES]) {
                lists.set(theme, [...(lists.get(theme) || []), at]);
            }
        }
        // The topic's own themes come first when there are too many for the stage.
        const weight = ([theme, list]) => list.length * (meta.themes[theme][2] === state.topic ? 1.6 : 1);
        const shown = [...lists].sort((a, b) => weight(b) - weight(a) || a[0] - b[0]).slice(0, width < 620 ? 14 : 22);
        const circles = shown.length ? packed(shown.map(([theme, list]) => ({ id: theme, name: meta.themes[theme][1], list, size: list.length })), 2) : [];
        bubbles(circles, isNew, (circle) => {
            from = [circle.x, circle.y];
            choose({ theme: circle.id });
        });
        head([['All topics', { topic: -1, theme: -1 }], [meta.topics[state.topic][2], null]],
            circles.length ? 'What this topic is made of. Click a circle to see the single works. A work can be in several circles.' : 'No theme was found in these works. They stand in the list.');
        shareKey();
    }

    function sceneWorks() {
        const isNew = fresh('works' + state.topic + '-' + state.theme);
        const all = chosen().sort(byCitations);
        const list = all.slice(0, MOST);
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

        // One stop for the Tab key, the arrows go from work to work: hundreds of stops would be a trap.
        const stop = me ? me.id : list[0];
        const start = from || [width / 2, height / 2];
        const dots = root.select('.x-atlas-dots').selectAll('circle').data(circles, (d) => d.id).join((enter) => enter.append('circle')
            .attr('class', 'x-atlas-b').attr('role', 'button').attr('data-work', (d) => d.id).attr('cx', start[0]).attr('cy', start[1]).attr('r', 0));
        dots.attr('tabindex', (d) => (d.id === stop ? 0 : -1)).attr('aria-label', (d) => works[d.id][TITLE])
            .on('click', (event, d) => openWork(d.id))
            .on('keydown', (event, d) => {
                const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key];
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    openWork(d.id);
                } else if (step) {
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
                    const place = event.currentTarget.getBoundingClientRect();
                    workTip({ clientX: place.right, clientY: place.bottom }, d.id);
                }
            })
            .on('blur pointerleave', hideTip)
            .on('pointermove', (event, d) => {
                if (event.pointerType === 'mouse') {
                    workTip(event, d.id);
                }
            })
            .attr('stroke', (d) => style(d.id === state.work ? '--at-sel' : '--at-edge')).attr('stroke-width', (d) => (d.id === state.work ? 4 : 1));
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

        let hint = 'Each circle is one work' + (all.length > MOST ? ', the ' + MOST + ' most cited of ' + number(all.length) : '') + '. Bigger means more citations. Click one to follow its links.';
        if (me && links) {
            hint = near.size === 1 ? '1 linked work here cites it or is cited by it.' : near.size ? near.size + ' linked works here cite it or are cited by it.' : 'No citation link to another work in this circle.';
        }
        head([['All topics', { topic: -1, theme: -1 }], [meta.topics[state.topic][2], { theme: -1 }], [meta.themes[state.theme][1], null]], hint);
        key(String(FIRST), now + ', darker = newer');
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

    function listPanel() {
        const list = chosen().sort(byCitations);
        const topic = meta.topics[state.topic];
        const theme = meta.themes[state.theme];

        return [
            kindOf(theme ? 'Theme' : topic ? 'Topic' : 'Overview'),
            el('h3', { tabindex: -1 }, theme ? theme[1] : topic ? topic[1] : 'All works'),
            topic && !theme ? el('p', {}, topic[3]) : null,
            el('p', {}, el('span', { class: 'x-atlas-num' }, number(list.length)), (list.length === 1 ? ' work' : ' works')
                + (list.length > 4 ? ', ' + Math.round(newShare(list) * 100) + '% since ' + recent : '')),
            list.length ? el('h4', {}, 'Most cited') : null,
            ...list.slice(0, 8).map(row),
        ].filter(Boolean);
    }

    function workPanel(at) {
        const work = works[at];
        const section = (title, list, most) => (list.length ? [el('h4', {}, title), ...list.slice(0, most).map(row),
            ...(list.length > most ? [el('p', { class: 'x-small x-muted' }, 'and ' + number(list.length - most) + ' more')] : [])] : []);
        const parts = [
            el('button', { type: 'button', class: 'btn btn-outline x-btn-sm', click: closeWork }, 'Back to the list'),
            kindOf(meta.types[work[TYPE]][1] + (work[YEAR] ? ', ' + work[YEAR] : '')),
            el('h3', { tabindex: -1 }, work[TITLE]),
            el('p', {}, work[AUTHORS] || 'No author recorded'),
            work[VENUE] ? el('p', { class: 'x-muted' }, work[VENUE]) : null,
            // An abstract of a conference has its page there.
            el('p', {}, el('a', { class: 'btn btn-primary x-btn-sm', href: work[ADDRESS] }, work[ADDRESS].startsWith('/database/') ? 'Open in the database' : 'Open the abstract')),
            el('p', { class: 'x-small x-muted' }, (work[CITED] ? 'Cited ' + number(work[CITED]) + (work[CITED] === 1 ? ' time' : ' times') + ' worldwide. ' : '')
                + (work[OPEN] ? 'A free version is known. ' : '') + (work[REVIEWED] ? 'Reviewed.' : 'Found by machine, not yet reviewed by a person.')),
        ].filter(Boolean);
        if (links) {
            const citing = [];
            links.forEach((entry, other) => {
                if (entry[0].includes(at)) {
                    citing.push(other);
                }
            });
            parts.push(...section('Builds on', [...links[at][0]].sort(byCitations), 5), ...section('Taken up by', citing.sort(byCitations), 5), ...section('Reads like', links[at][1], 4));
        } else {
            parts.push(el('p', { class: 'x-small x-muted' }, linksFailed ? 'Its links could not be loaded.' : 'Loading its links'));
        }

        return parts;
    }

    start().catch(failed);
})();
