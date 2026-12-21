@extends('layouts.app')
@section('title', 'Knowledge ontology graph')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">GOVERNED AI GUIDANCE</div>
        <h1 class="page-title">Knowledge ontology graph</h1>
        <p class="text-secondary mb-0">How approved concepts are connected: vocabulary v{{ $vocabularyVersion }}, {{ $conceptCount }} concepts, {{ $assertionCount }} active assertions. Only approved assertions are traversable by retrieval; proposed items are shown dashed for review context.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('automation-knowledge.review') }}" class="btn btn-outline-primary"><i class="bi bi-inboxes me-1"></i>Review proposals</a>
        @if(auth()->user()->hasAnyPermission(['knowledge.manage', 'knowledge.approve']))
        <a href="{{ route('automation-knowledge.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Knowledge sources</a>
        @endif
    </div>
</div>

<div class="card panel-card mb-3">
    <div class="card-body py-2">
        <div class="row g-2 align-items-center">
            <div class="col-md-3">
                <input type="search" id="graphSearch" class="form-control form-control-sm" placeholder="Search key, label, or alias…" aria-label="Search concepts">
            </div>
            <div class="col-md-3">
                <select id="graphTypeFilter" class="form-select form-select-sm" aria-label="Filter by concept type">
                    <option value="">All concept types</option>
                </select>
            </div>
            <div class="col-md-3">
                <select id="graphPredicateFilter" class="form-select form-select-sm" aria-label="Filter by predicate">
                    <option value="">All predicates</option>
                </select>
            </div>
            <div class="col-md-3 d-flex align-items-center gap-3">
                <div class="form-check form-switch mb-0">
                    <input class="form-check-input" type="checkbox" id="graphShowProposed">
                    <label class="form-check-label small" for="graphShowProposed">Show proposed</label>
                </div>
                <button type="button" id="graphReset" class="btn btn-sm btn-outline-secondary ms-auto"><i class="bi bi-arrow-counterclockwise me-1"></i>Reset</button>
            </div>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-9">
        <div class="card panel-card">
            <div class="card-body p-0 position-relative">
                <svg id="ontologyGraph" style="width: 100%; height: 70vh; display: block; cursor: grab;" role="img" aria-label="Force-directed graph of ontology concepts and assertions"></svg>
                <div id="graphEmpty" class="position-absolute top-50 start-50 translate-middle text-secondary text-center d-none">
                    <i class="bi bi-diagram-3 fs-1 d-block mb-2"></i>
                    No approved concepts yet. Run <code>php artisan automation-knowledge:sync-catalogues</code> or propose concepts to populate the ontology.
                </div>
            </div>
        </div>
        <div class="small text-secondary mt-2">
            Scroll to zoom, drag the background to pan, drag a node to pin it, click a node for details.
            Solid lines are approved assertions (projected into the traversal edges); dashed lines are proposed and not yet traversable.
        </div>
    </div>
    <div class="col-lg-3">
        <div class="card panel-card mb-3">
            <div class="card-body" id="graphDetails">
                <div class="eyebrow">DETAILS</div>
                <p class="small text-secondary mb-0 mt-2">Click a concept to see its provenance, scope, and relationships.</p>
            </div>
        </div>
        <div class="card panel-card">
            <div class="card-body">
                <div class="eyebrow mb-2">CONCEPT TYPES</div>
                <div id="graphLegend" class="d-flex flex-column gap-1 small"></div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('vendor-scripts')
<script src="https://cdn.jsdelivr.net/npm/d3@7.9.0/dist/d3.min.js"></script>
@endpush

@push('scripts')
<script>
(function () {
    'use strict';

    const palette = ['#2563eb', '#dc2626', '#059669', '#d97706', '#7c3aed', '#db2777', '#0891b2', '#65a30d',
        '#ea580c', '#4f46e5', '#0d9488', '#b91c1c', '#9333ea', '#15803d', '#c2410c', '#1d4ed8', '#be185d', '#475569'];
    const svg = d3.select('#ontologyGraph');
    const details = document.getElementById('graphDetails');
    const emptyState = document.getElementById('graphEmpty');
    const searchInput = document.getElementById('graphSearch');
    const typeFilter = document.getElementById('graphTypeFilter');
    const predicateFilter = document.getElementById('graphPredicateFilter');
    const showProposed = document.getElementById('graphShowProposed');

    let data = { nodes: [], links: [] };
    let typeColor = () => '#475569';
    let simulation = null;
    let selectedId = null;

    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (ch) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    })[ch]);

    fetch(@json(route('automation-knowledge.graph-data')), { headers: { Accept: 'application/json' } })
        .then((response) => {
            if (!response.ok) throw new Error('Failed to load graph data');
            return response.json();
        })
        .then((payload) => {
            data = payload;
            initControls();
            render();
        })
        .catch(() => {
            emptyState.classList.remove('d-none');
            emptyState.innerHTML = '<i class="bi bi-exclamation-triangle fs-1 d-block mb-2"></i>Could not load the ontology graph data.';
        });

    function initControls() {
        const types = [...new Set(data.nodes.map((node) => node.type))].sort();
        typeColor = d3.scaleOrdinal(types, palette.slice(0, Math.max(types.length, 1)));

        const typeLabels = new Map(data.nodes.map((node) => [node.type, node.type_label]));
        for (const type of types) {
            const option = document.createElement('option');
            option.value = type;
            option.textContent = typeLabels.get(type) || type;
            typeFilter.appendChild(option);
        }

        for (const predicate of [...new Set(data.links.map((link) => link.predicate))].sort()) {
            const option = document.createElement('option');
            option.value = predicate;
            option.textContent = predicate;
            predicateFilter.appendChild(option);
        }

        const legend = document.getElementById('graphLegend');
        legend.innerHTML = types.map((type) => '<span><span class="d-inline-block rounded-circle me-2" '
            + 'style="width: .7rem; height: .7rem; background:' + typeColor(type) + '"></span>'
            + escapeHtml(typeLabels.get(type) || type) + '</span>').join('');

        for (const control of [typeFilter, predicateFilter, showProposed]) {
            control.addEventListener('change', render);
        }
        searchInput.addEventListener('input', render);
        document.getElementById('graphReset').addEventListener('click', () => {
            searchInput.value = '';
            typeFilter.value = '';
            predicateFilter.value = '';
            showProposed.checked = false;
            selectedId = null;
            renderDetails(null);
            render();
        });
    }

    function visibleGraph() {
        const includeProposed = showProposed.checked;
        const type = typeFilter.value;
        const predicate = predicateFilter.value;

        let nodes = data.nodes.filter((node) => includeProposed || node.state === 'approved');
        if (type) nodes = nodes.filter((node) => node.type === type);
        const nodeIds = new Set(nodes.map((node) => node.id));

        let links = data.links.filter((link) => (includeProposed || link.state === 'approved')
            && nodeIds.has(link.source.id ?? link.source) && nodeIds.has(link.target.id ?? link.target));
        if (predicate) links = links.filter((link) => link.predicate === predicate);

        if (predicate) {
            // Keep only concepts participating in the selected predicate.
            const connected = new Set();
            for (const link of links) {
                connected.add(link.source.id ?? link.source);
                connected.add(link.target.id ?? link.target);
            }
            nodes = nodes.filter((node) => connected.size === 0 || connected.has(node.id));
        }

        return { nodes, links };
    }

    function matchesSearch(node, term) {
        if (!term) return false;
        const haystack = [node.key, node.label, ...(node.aliases || [])].join(' ').toLowerCase();
        return haystack.includes(term);
    }

    function render() {
        const { nodes, links } = visibleGraph();
        const term = searchInput.value.trim().toLowerCase();
        svg.selectAll('*').remove();
        emptyState.classList.toggle('d-none', nodes.length > 0);
        if (simulation) simulation.stop();
        if (!nodes.length) return;

        const { width, height } = svg.node().getBoundingClientRect();
        const container = svg.append('g');

        svg.append('defs').append('marker')
            .attr('id', 'graphArrow').attr('viewBox', '0 -5 10 10')
            .attr('refX', 22).attr('refY', 0).attr('markerWidth', 6).attr('markerHeight', 6).attr('orient', 'auto')
            .append('path').attr('d', 'M0,-5L10,0L0,5').attr('fill', '#94a3b8');

        svg.call(d3.zoom().scaleExtent([0.2, 4]).on('zoom', (event) => container.attr('transform', event.transform)));

        const link = container.append('g').selectAll('line').data(links).join('line')
            .attr('stroke', '#94a3b8').attr('stroke-width', 1.2)
            .attr('stroke-dasharray', (d) => d.state === 'approved' ? null : '4 3')
            .attr('marker-end', 'url(#graphArrow)');
        link.append('title').text((d) => d.predicate + ' · ' + d.state + ' · ' + d.scope);

        const linkLabel = container.append('g').selectAll('text').data(links).join('text')
            .text((d) => d.predicate)
            .attr('font-size', 7).attr('fill', '#64748b').attr('text-anchor', 'middle');

        const node = container.append('g').selectAll('g').data(nodes, (d) => d.id).join('g')
            .style('cursor', 'pointer')
            .call(d3.drag()
                .on('start', (event, d) => { if (!event.active) simulation.alphaTarget(0.25).restart(); d.fx = d.x; d.fy = d.y; })
                .on('drag', (event, d) => { d.fx = event.x; d.fy = event.y; })
                .on('end', (event) => { if (!event.active) simulation.alphaTarget(0); }))
            .on('click', (event, d) => { selectedId = d.id; renderDetails(d); highlight(); event.stopPropagation(); });

        node.append('circle')
            .attr('r', (d) => 7 + Math.min(d.degree, 10))
            .attr('fill', (d) => typeColor(d.type))
            .attr('fill-opacity', (d) => d.state === 'approved' ? 0.9 : 0.35)
            .attr('stroke', '#0f172a').attr('stroke-width', 1)
            .attr('stroke-dasharray', (d) => d.state === 'approved' ? null : '3 2');

        node.append('text')
            .text((d) => d.label)
            .attr('font-size', 9).attr('dy', (d) => -(11 + Math.min(d.degree, 10)))
            .attr('text-anchor', 'middle').attr('fill', 'currentColor');

        node.append('title').text((d) => d.key + '\n' + d.type_label + ' · ' + d.state + ' · ' + d.scope);

        function highlight() {
            node.select('circle')
                .attr('stroke-width', (d) => d.id === selectedId || matchesSearch(d, term) ? 3 : 1)
                .attr('stroke', (d) => d.id === selectedId ? '#f59e0b' : (matchesSearch(d, term) ? '#ef4444' : '#0f172a'));
        }
        highlight();
        svg.on('click', () => { selectedId = null; renderDetails(null); highlight(); });

        simulation = d3.forceSimulation(nodes)
            .force('link', d3.forceLink(links).id((d) => d.id).distance(90).strength(0.5))
            .force('charge', d3.forceManyBody().strength(-220))
            .force('center', d3.forceCenter(width / 2, height / 2))
            .force('collide', d3.forceCollide().radius((d) => 16 + Math.min(d.degree, 10)))
            .on('tick', () => {
                link.attr('x1', (d) => d.source.x).attr('y1', (d) => d.source.y)
                    .attr('x2', (d) => d.target.x).attr('y2', (d) => d.target.y);
                linkLabel.attr('x', (d) => (d.source.x + d.target.x) / 2)
                    .attr('y', (d) => (d.source.y + d.target.y) / 2 - 3);
                node.attr('transform', (d) => 'translate(' + d.x + ',' + d.y + ')');
            });
    }

    function renderDetails(node) {
        if (!node) {
            details.innerHTML = '<div class="eyebrow">DETAILS</div>'
                + '<p class="small text-secondary mb-0 mt-2">Click a concept to see its provenance, scope, and relationships.</p>';
            return;
        }
        const related = data.links
            .filter((link) => (link.source.id ?? link.source) === node.id || (link.target.id ?? link.target) === node.id)
            .map((link) => {
                const outgoing = (link.source.id ?? link.source) === node.id;
                const otherId = outgoing ? (link.target.id ?? link.target) : (link.source.id ?? link.source);
                const other = data.nodes.find((candidate) => candidate.id === otherId);
                return '<li class="mb-1">' + (outgoing ? '' : '<i class="bi bi-arrow-left-short"></i> ')
                    + '<span class="badge text-bg-light border">' + escapeHtml(link.predicate) + '</span> '
                    + (outgoing ? '<i class="bi bi-arrow-right-short"></i> ' : '')
                    + escapeHtml(other ? other.label : '#' + otherId)
                    + (link.state !== 'approved' ? ' <span class="badge text-bg-warning">proposed</span>' : '')
                    + '</li>';
            });
        details.innerHTML = '<div class="eyebrow">DETAILS</div>'
            + '<h2 class="h6 mt-2 mb-1">' + escapeHtml(node.label) + '</h2>'
            + '<div class="small font-monospace text-secondary mb-2">' + escapeHtml(node.key) + '</div>'
            + '<div class="d-flex flex-wrap gap-1 mb-2">'
            + '<span class="badge text-bg-light border">' + escapeHtml(node.type_label) + '</span>'
            + '<span class="badge ' + (node.state === 'approved' ? 'text-bg-success' : 'text-bg-warning') + '">' + escapeHtml(node.state) + '</span>'
            + '<span class="badge text-bg-light border">' + escapeHtml(node.scope) + '</span>'
            + '<span class="badge text-bg-light border">origin: ' + escapeHtml(node.origin) + '</span>'
            + '</div>'
            + (node.origin_version ? '<div class="small text-secondary mb-2">From ' + escapeHtml(node.origin_version) + '</div>' : '')
            + (node.description ? '<p class="small mb-2">' + escapeHtml(node.description) + '</p>' : '')
            + (node.aliases && node.aliases.length
                ? '<div class="small text-secondary mb-2">Aliases: ' + node.aliases.map(escapeHtml).join(', ') + '</div>' : '')
            + '<div class="eyebrow mt-3 mb-1">RELATIONSHIPS</div>'
            + (related.length ? '<ul class="list-unstyled small mb-0">' + related.join('') + '</ul>'
                : '<p class="small text-secondary mb-0">No active assertions.</p>');
    }
})();
</script>
@endpush
