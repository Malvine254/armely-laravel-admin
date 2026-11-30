/*
 * Admin helper: turn an uploaded case-study / white-paper PDF into the labelled
 * "one-pager" text that CaseStudiesController::buildOnePagerDocument() renders
 * (EYEBROW / HEADLINE / INTRO / CHALLENGE / SOLUTION / TABLE / CTA).
 *
 * Runs entirely in the admin's browser with pdf.js (loaded lazily from cdnjs,
 * which the site CSP already allows). Uses text positions, so two-column
 * layouts and Before/After tables are rebuilt instead of read as one stream.
 *
 *   ArmelyPdfOnePager.extract(file, { kind: 'case_study'|'white_paper', category })
 *     -> Promise<{ labelled, html, headline, warnings[] }>
 */
(function (global) {
    'use strict';

    var PDFJS_VERSION = '3.11.174';
    var PDFJS_BASE = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/' + PDFJS_VERSION + '/';
    var loading = null;

    function loadScript(src) {
        return new Promise(function (resolve, reject) {
            var s = document.createElement('script');
            s.src = src;
            s.async = true;
            s.crossOrigin = 'anonymous';
            s.onload = resolve;
            s.onerror = function () { reject(new Error('Could not load ' + src)); };
            document.head.appendChild(s);
        });
    }

    // Loading the worker as a plain script makes pdf.js run it on the main thread,
    // so no worker-src CSP change is needed.
    function loadPdfJs() {
        if (global.pdfjsLib && global.pdfjsWorker) {
            return Promise.resolve(global.pdfjsLib);
        }
        if (!loading) {
            loading = loadScript(PDFJS_BASE + 'pdf.min.js')
                .then(function () { return loadScript(PDFJS_BASE + 'pdf.worker.min.js'); })
                .then(function () {
                    global.pdfjsLib.GlobalWorkerOptions.workerSrc = PDFJS_BASE + 'pdf.worker.min.js';
                    return global.pdfjsLib;
                });
        }
        return loading;
    }

    // ───────────────────────── text helpers ─────────────────────────

    var BULLET_RE = /^[•▪●◦‣⁃∙·■□➢✓✔\-\*–]\s*/;

    function clean(s) {
        return String(s || '').replace(/\s+/g, ' ').replace(/­/g, '').trim();
    }

    // "W H I T E  P A P E R" -> "WHITE PAPER"
    function unspace(s) {
        if (/^(?:\S\s){3,}\S(?:\s{2,}(?:\S\s)*\S)*$/.test(s)) {
            return s.split(/\s{2,}/).map(function (w) { return w.replace(/\s/g, ''); }).join(' ');
        }
        return s;
    }

    function joinWrapped(a, b) {
        if (!a) return b;
        if (/-$/.test(a) && /^[a-z]/.test(b)) return a.slice(0, -1) + b; // hyphenated wrap
        return a + ' ' + b;
    }

    function isNoise(text) {
        var t = text.toLowerCase();
        return /^page\s*\d+$/.test(t) || /^\d+$/.test(t) || t === 'armely' ||
            /^(copyright|©)/.test(t) || /all rights reserved/.test(t);
    }

    function truncate(s, n) {
        s = clean(s);
        if (s.length <= n) return s;
        var cut = s.slice(0, n);
        var stop = Math.max(cut.lastIndexOf('. '), cut.lastIndexOf('; '));
        return (stop > n * 0.5 ? cut.slice(0, stop + 1) : cut.replace(/\s+\S*$/, '') + '…');
    }

    // ───────────────────────── layout reconstruction ─────────────────────────

    async function readPage(pdf, pageNo) {
        var page = await pdf.getPage(pageNo);
        var viewport = page.getViewport({ scale: 1 });
        // Operator list resolves fonts so bold faces can be detected by name.
        try { await page.getOperatorList(); } catch (e) { /* bold detection degrades */ }
        var content = await page.getTextContent();

        var items = [];
        content.items.forEach(function (it) {
            if (!it.str || !it.str.trim()) return;
            var t = it.transform;
            var size = Math.round(Math.hypot(t[2], t[3]) * 10) / 10 || it.height || 10;
            var fontName = '';
            try { fontName = (page.commonObjs.get(it.fontName) || {}).name || ''; } catch (e) { fontName = ''; }
            items.push({
                str: it.str,
                x: t[4],
                y: t[5],
                w: it.width,
                size: size,
                bold: /bold|black|heavy|semibold|demi/i.test(fontName)
            });
        });

        return { width: viewport.width, height: viewport.height, items: items };
    }

    // Group items into visual lines, then split each line into segments at large gaps.
    function buildLines(page) {
        var items = page.items.slice().sort(function (a, b) { return b.y - a.y || a.x - b.x; });
        var lines = [];
        items.forEach(function (it) {
            var line = null;
            for (var i = lines.length - 1; i >= 0 && i >= lines.length - 3; i--) {
                if (Math.abs(lines[i].y - it.y) <= Math.max(2, it.size * 0.35)) { line = lines[i]; break; }
            }
            if (!line) { line = { y: it.y, items: [] }; lines.push(line); }
            line.items.push(it);
        });

        var top = page.height * 0.935, bottom = page.height * 0.065;
        return lines.map(function (line) {
            line.items.sort(function (a, b) { return a.x - b.x; });
            var segs = [];
            line.items.forEach(function (it) {
                var last = segs[segs.length - 1];
                var gap = last ? it.x - (last.x + last.w) : Infinity;
                if (last && gap < Math.max(10, it.size * 1.2)) {
                    last.text += (gap > it.size * 0.15 && !/\s$/.test(last.text) && !/^\s/.test(it.str) ? ' ' : '') + it.str;
                    last.w = it.x + it.w - last.x;
                    last.size = Math.max(last.size, it.size);
                    last.bold = last.bold && it.bold;
                } else {
                    segs.push({ x: it.x, w: it.w, text: it.str, size: it.size, bold: it.bold });
                }
            });
            // A lone bullet glyph is its own segment; fold it into the text after it.
            var merged = [];
            segs.forEach(function (s) {
                s.text = clean(s.text);
                var prev = merged[merged.length - 1];
                if (prev && prev.bulletOnly) {
                    prev.text = s.text; prev.w = s.x + s.w - prev.x; prev.size = s.size; prev.bold = s.bold;
                    prev.textX = s.x; prev.bulletOnly = false; prev.bullet = true;
                    return;
                }
                if (/^[•▪●◦‣∙·■➢\-–]$/.test(s.text)) {
                    s.bulletOnly = true;
                } else if (BULLET_RE.test(s.text) && /^[^\w(“"']/.test(s.text)) {
                    s.bullet = true; s.text = s.text.replace(BULLET_RE, ''); s.textX = s.x;
                }
                merged.push(s);
            });
            line.segs = merged.filter(function (s) { return s.text && !s.bulletOnly; });
            line.size = Math.max.apply(null, line.segs.map(function (s) { return s.size; }).concat([0]));
            line.inMargin = line.y > top || line.y < bottom;
            return line;
        }).filter(function (l) { return l.segs.length && !l.inMargin; });
    }

    function bodySize(pages) {
        var counts = {};
        pages.forEach(function (p) {
            p.lines.forEach(function (l) {
                l.segs.forEach(function (s) {
                    var k = Math.round(s.size);
                    counts[k] = (counts[k] || 0) + s.text.length;
                });
            });
        });
        var best = 10, max = -1;
        Object.keys(counts).forEach(function (k) { if (counts[k] > max) { max = counts[k]; best = +k; } });
        return best;
    }

    function isHeadingSeg(seg, body) {
        var t = seg.text;
        if (seg.bullet || t.length > 110) return false;
        if (seg.size >= body * 1.18) return true;
        return seg.bold && !/[.,;]$/.test(t) && t.length < 95;
    }

    /*
     * Turn one page's lines into ordered blocks:
     *   { type: 'heading'|'para'|'bullet', text, size }
     *   { type: 'columns', left: [blocks], right: [blocks] }
     *   { type: 'table', header: [..], rows: [[..]] }
     */
    function pageBlocks(page, body) {
        // Column boundary: set from the gap in the line that opens a two-column region
        // (columns are rarely split exactly at the page centre).
        var colX = page.width / 2;
        var lineH = body * 1.45;
        var out = [];
        var i = 0;
        var lines = page.lines;

        function isSplitLine(l) {
            if (!l || l.segs.length < 2) return false;
            for (var k = 1; k < l.segs.length; k++) {
                if (l.segs[k].x - (l.segs[k - 1].x + l.segs[k - 1].w) > 18) return true;
            }
            return false;
        }

        function side(seg) {
            var end = seg.x + seg.w;
            if (seg.x < colX - 6 && end > colX + 12) return 'F';
            return seg.x < colX - 6 ? 'L' : 'R';
        }

        // Typical baseline-to-baseline distance in a run of lines (lower quartile of gaps).
        function typicalGap(lineList) {
            var gaps = [];
            for (var g = 1; g < lineList.length; g++) {
                var d = lineList[g - 1].y - lineList[g].y;
                if (d > 2) gaps.push(d);
            }
            if (!gaps.length) return lineH;
            gaps.sort(function (a, b) { return a - b; });
            return Math.min(gaps[Math.floor(gaps.length / 4)], lineH * 1.3);
        }

        function flowBlocks(lineList) {
            var blocks = [];
            var cur = null, prevY = null, prevSize = null;
            var paraGap = typicalGap(lineList) * 1.35;
            lineList.forEach(function (line) {
                line.segs.forEach(function (seg) {
                    var gap = prevY === null ? 0 : prevY - line.y;
                    var heading = isHeadingSeg(seg, body);
                    var startNew = !cur || heading || seg.bullet ||
                        gap > paraGap ||
                        (cur.type === 'heading' && !heading) ||
                        (cur.type === 'heading' && Math.abs((cur.size || 0) - seg.size) > 1.5);
                    // continue a wrapped heading of the same size
                    if (cur && cur.type === 'heading' && heading && Math.abs(cur.size - seg.size) <= 1 &&
                        gap <= seg.size * 1.6 && !/[?:]$/.test(cur.text)) {
                        startNew = false;
                    }
                    // continuation of a bullet: same indent, not a new bullet
                    if (cur && cur.type === 'bullet' && !seg.bullet && !heading &&
                        gap <= paraGap && Math.abs(seg.x - (cur.textX || seg.x)) < 14) {
                        startNew = false;
                    }
                    if (startNew) {
                        cur = { type: heading ? 'heading' : (seg.bullet ? 'bullet' : 'para'), text: seg.text, size: seg.size, textX: seg.textX || seg.x };
                        blocks.push(cur);
                    } else {
                        cur.text = joinWrapped(cur.text, seg.text);
                    }
                    prevY = line.y; prevSize = seg.size;
                });
            });
            return blocks;
        }

        while (i < lines.length) {
            if (!isSplitLine(lines[i])) {
                // full-width run until the next split line
                var run = [];
                while (i < lines.length && !isSplitLine(lines[i])) { run.push(lines[i]); i++; }
                Array.prototype.push.apply(out, flowBlocks(run));
                continue;
            }

            var opener = lines[i];
            colX = opener.segs[opener.segs.length - 1].x;
            // two-column region: until a line that spans both halves
            var region = [];
            while (i < lines.length) {
                var rl = lines[i];
                if (rl.segs.some(function (s) { return side(s) === 'F'; }) && rl.segs.length === 1 && region.length) break;
                // a table starting right under a two-column block is its own region
                if (region.length && !isTableHeader(region[0], region.slice(1)) && isTableHeader(rl, lines.slice(i + 1, i + 4))) break;
                region.push(rl); i++;
            }
            out.push(regionBlock(region, side, flowBlocks, body, typicalGap));
        }
        return out;
    }

    // A table header row: 2+ short labels, no questions, nothing bulleted right below it.
    function isTableHeader(line, nextLines) {
        if (!line || line.segs.length < 2) return false;
        var texts = line.segs.map(function (s) { return s.text; });
        if (/^before$/i.test(texts[0]) && /^after$/i.test(texts[1] || '')) return true;
        if (!line.segs.every(function (s) { return s.bold; })) return false;
        if (texts.some(function (t) { return t.length > 30 || /[?.]$/.test(t); })) return false;
        return !(nextLines || []).slice(0, 3).some(function (l) { return l.segs.some(function (s) { return s.bullet; }); });
    }

    function regionBlock(region, side, flowBlocks, body, typicalGap) {
        var first = region[0];
        var headerTexts = first.segs.map(function (s) { return s.text; });
        var looksLikeTable = isTableHeader(first, region.slice(1));

        if (looksLikeTable) {
            var cols = first.segs.map(function (s) { return s.x; });
            var colOf = function (x) {
                var best = 0;
                cols.forEach(function (cx, ci) { if (x >= cx - 6) best = ci; });
                return best;
            };
            var rows = [], row = null, prevY = null;
            var rowGap = typicalGap(region.slice(1)) * 1.4;
            region.slice(1).forEach(function (l) {
                var gap = prevY === null ? Infinity : prevY - l.y;
                var newRow = !row || gap > rowGap;
                if (newRow) { row = cols.map(function () { return ''; }); rows.push(row); }
                l.segs.forEach(function (s) {
                    var c = colOf(s.x);
                    row[c] = joinWrapped(row[c], s.text);
                });
                prevY = l.y;
            });
            return { type: 'table', header: headerTexts, rows: rows.filter(function (r) { return r.join('').trim(); }) };
        }

        var left = [], right = [];
        region.forEach(function (l) {
            var ls = { y: l.y, segs: [] }, rs = { y: l.y, segs: [] };
            l.segs.forEach(function (s) { (side(s) === 'R' ? rs : ls).segs.push(s); });
            if (ls.segs.length) left.push(ls);
            if (rs.segs.length) right.push(rs);
        });
        return { type: 'columns', left: flowBlocks(left), right: flowBlocks(right) };
    }

    // ───────────────────────── mapping to one-pager labels ─────────────────────────

    var RE_CHALLENGE = /(describe|challenge|problem|situation|pain|need to know|why it matters|risks?|issues?|sound familiar)/i;
    var RE_SOLUTION = /(armely|built|solution|approach|summary|what we|how we|delivered|our work|overview)/i;
    var RE_CTA = /(book|talk|contact|engage|schedule|get started|let'?s|free .*(review|assessment|consult))/i;

    function sectionsFrom(blocks) {
        var sections = [], cur = null;
        function push(b) {
            if (b.type === 'heading') {
                cur = { heading: b.text, size: b.size, paras: [], bullets: [], table: null };
                sections.push(cur);
                return;
            }
            if (!cur) { cur = { heading: '', size: 0, paras: [], bullets: [], table: null }; sections.push(cur); }
            if (b.type === 'bullet') cur.bullets.push(b.text);
            else if (b.type === 'para') cur.paras.push(b.text);
            else if (b.type === 'table') cur.table = cur.table || b;
        }
        blocks.forEach(function (b) {
            if (b.type === 'columns') {
                // each column reads as its own run of sections
                b.left.forEach(push);
                cur = null;
                b.right.forEach(push);
                cur = null;
            } else {
                push(b);
            }
        });
        return sections;
    }

    function toLabelled(pages, opts) {
        var kind = opts.kind || 'case_study';
        var body = bodySize(pages);
        var allBlocks = [];
        pages.forEach(function (p, idx) {
            p.blocks = pageBlocks(p, body);
            p.blocks.forEach(function (b) { b.page = idx; });
            Array.prototype.push.apply(allBlocks, p.blocks);
        });

        // Headline: the largest text on page 1 (ignoring the brand wordmark), joined across wrapped lines.
        var firstPage = pages[0] ? pages[0].blocks : [];
        var headlineIdx = -1, headlineSize = 0;
        firstPage.forEach(function (b, idx) {
            if (b.type !== 'heading' || /^armely$/i.test(clean(b.text))) return;
            if (b.size > headlineSize + 0.5) { headlineSize = b.size; headlineIdx = idx; }
        });
        var headline = headlineIdx >= 0 ? firstPage[headlineIdx].text : '';
        // Cover pages split the title across sizes/colours ("Microsoft Copilot for" / "Public Sector").
        var nxt = firstPage[headlineIdx + 1];
        if (nxt && nxt.type === 'heading' && nxt.size >= headlineSize * 0.85 && headline.length + nxt.text.length < 140) {
            headline = headline + ' ' + nxt.text;
            headlineIdx++;
        }

        // Eyebrow: short uppercase line just above the headline.
        var eyebrow = '';
        for (var e = headlineIdx - 1; e >= 0 && e >= headlineIdx - 3; e--) {
            var cand = unspace(clean(firstPage[e].text));
            if (cand.length <= 40 && cand === cand.toUpperCase() && !/^armely$/i.test(cand) && !/technology advisory/i.test(cand)) {
                eyebrow = cand; break;
            }
        }
        if (opts.category && (!eyebrow || /^(case study|white paper)$/i.test(eyebrow))) {
            eyebrow = opts.category;
        }
        if (!eyebrow && kind === 'white_paper') eyebrow = 'White Paper';

        // Intro: first paragraph after the headline.
        var intro = '';
        for (var k = headlineIdx + 1; k < firstPage.length; k++) {
            var bk = firstPage[k];
            if ((bk.type === 'para' || (bk.type === 'heading' && bk.size < headlineSize * 0.75)) && clean(bk.text).length > 25) { intro = bk.text; break; }
            if (bk.type === 'columns' || bk.type === 'table') break;
        }

        var afterHeadline = allBlocks.slice(allBlocks.indexOf(firstPage[headlineIdx]) + 1).filter(function (b) {
            return !((b.type === 'para' || b.type === 'heading') && b.text === intro);
        });
        var sections = sectionsFrom(afterHeadline).filter(function (s) {
            return s.heading && !isNoise(clean(s.heading));
        });

        var warnings = [];

        // CHALLENGE: heading that reads like the problem, else the first section with bullets.
        var challenge = sections.find(function (s) { return RE_CHALLENGE.test(s.heading) && (s.bullets.length || s.paras.length); }) ||
            sections.find(function (s) { return s.bullets.length >= 2; });
        // SOLUTION: heading that reads like the answer, else the first prose section that isn't the challenge.
        var solution = sections.find(function (s) { return s !== challenge && RE_SOLUTION.test(s.heading) && s.paras.length; }) ||
            sections.find(function (s) { return s !== challenge && s.paras.length >= 1 && !RE_CTA.test(s.heading); });
        // CTA: last section that invites contact.
        var cta = null;
        sections.forEach(function (s) { if (RE_CTA.test(s.heading) && s !== challenge && s !== solution) cta = s; });

        var challengeItems = [];
        if (challenge) {
            challengeItems = (challenge.bullets.length ? challenge.bullets : challenge.paras)
                .map(function (t) { return truncate(t, 220); })
                .filter(Boolean)
                .slice(0, 7);
        }
        var solutionParas = solution ? solution.paras.map(function (t) { return truncate(t, 700); }).slice(0, 3) : [];

        // TABLE: a two-column table in the document; for white papers, the section list.
        var tableLines = [];
        var tableHeading = 'At a glance';
        var tableBlock = allBlocks.find(function (b) { return b.type === 'table' && b.header.length === 2 && b.rows.length; });
        if (tableBlock) {
            var h = tableBlock.header;
            if (!(/^before$/i.test(h[0]) && /^after$/i.test(h[1]))) tableLines.push('# ' + h[0] + ' | ' + h[1]);
            else tableLines.push('Before | After');
            tableBlock.rows.slice(0, 8).forEach(function (r) {
                tableLines.push(truncate(r[0], 200) + ' | ' + truncate(r[1], 200));
            });
        }
        if (kind === 'white_paper') {
            var toc = [];
            allBlocks.forEach(function (b) {
                var m = b.type === 'heading' && clean(b.text).match(/^(section|chapter|part)\s+(\d+)\s*[:.\-–]\s*(.+)$/i);
                if (m && toc.length < 12) toc.push(m[1].charAt(0).toUpperCase() + m[1].slice(1).toLowerCase() + ' ' + m[2] + ' | ' + truncate(m[3], 120));
            });
            if (toc.length >= 2) {
                tableHeading = 'Inside this white paper';
                tableLines = ['# Section | What it covers'].concat(toc);
            }
        }

        if (!headline) { headline = opts.fallbackTitle || ''; warnings.push('No headline detected; used the title field.'); }
        if (!challengeItems.length) warnings.push('No challenge list detected.');
        if (!solutionParas.length) warnings.push('No solution text detected.');

        var out = [];
        if (eyebrow) out.push('EYEBROW: ' + eyebrow);
        out.push('HEADLINE: ' + clean(headline));
        if (intro) out.push('INTRO: ' + truncate(intro, 600));
        if (challengeItems.length) {
            out.push('CHALLENGE: ' + clean(challenge.heading));
            challengeItems.forEach(function (t) { out.push('- ' + t); });
        }
        if (solutionParas.length) {
            out.push('SOLUTION: ' + clean(solution.heading));
            solutionParas.forEach(function (p, idx) { if (idx) out.push(''); out.push(p); });
        }
        if (tableLines.length > 1) {
            out.push('TABLE: ' + tableHeading);
            Array.prototype.push.apply(out, tableLines);
        }
        if (cta) {
            out.push('CTA: ' + clean(cta.heading));
            out.push(truncate(cta.paras.concat(cta.bullets).join(' '), 320));
        }

        return { labelled: out.join('\n'), headline: clean(headline), warnings: warnings };
    }

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // One <p> per line keeps every label on its own line through CKEditor and the
    // server-side HTML→text normaliser.
    function toEditorHtml(labelled) {
        return labelled.split('\n').filter(function (l) { return l.trim() !== ''; })
            .map(function (l) { return '<p>' + escapeHtml(l) + '</p>'; }).join('\n');
    }

    async function extract(file, opts) {
        opts = opts || {};
        var pdfjs = await loadPdfJs();
        var data = file instanceof ArrayBuffer ? file : await file.arrayBuffer();
        var pdf = await pdfjs.getDocument({ data: data, isEvalSupported: false }).promise;
        var kind = opts.kind || 'case_study';
        // One-pagers: everything. White papers: the opening pages for the preview,
        // plus headings from the rest for the section list.
        var maxPages = kind === 'white_paper' ? Math.min(pdf.numPages, 20) : Math.min(pdf.numPages, 3);
        var pages = [];
        for (var p = 1; p <= maxPages; p++) {
            var page = await readPage(pdf, p);
            page.lines = buildLines(page);
            pages.push(page);
        }
        if (kind === 'white_paper' && pages.length > 3) {
            // Keep body content from the first 3 pages; later pages contribute headings only
            // (section list + closing CTA) so the free preview never mirrors the gated paper.
            var body = bodySize(pages);
            pages = pages.map(function (pg, idx) {
                if (idx < 3 || idx === pages.length - 1) return pg;
                pg.lines = pg.lines.filter(function (l) { return l.segs.some(function (s) { return isHeadingSeg(s, body); }); });
                return pg;
            });
        }
        var result = toLabelled(pages, opts);
        result.html = toEditorHtml(result.labelled);
        result.pageCount = pdf.numPages;
        return result;
    }

    global.ArmelyPdfOnePager = { extract: extract, toEditorHtml: toEditorHtml, loadPdfJs: loadPdfJs };
})(window);
