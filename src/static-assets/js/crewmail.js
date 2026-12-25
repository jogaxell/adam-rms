/*
 * The Crewmail PDF (pdfmake 0.2.6): window.CrewmailPdf.docDefinition(data) lays out the answer of api/projects/crewmail/data.php,
 * CrewmailPdf.sample(settings) gives a made-up job for the preview in the document settings.
 * The schedule is a timeline like the dashboard's, zoomed to the job: CrewmailPdf.layout() places it, timelineHtml() draws it on
 * the job page (with the styles of dashboardTimelineStyle.twig) and the PDF draws the same layout as vectors.
 * All pages are portrait except the schedule's, which are landscape.
 */
window.CrewmailPdf = (function () {
    var LINE = "#cccccc", ROW = "#f6f6f6", PAGE_WIDTH = 515, LANDSCAPE_WIDTH = 761;
    var BANDS = ["#dbe7f5", "#fbeecb", "#e0f0dc", "#f1e0f2"];
    var DAY_NAMES = ["So", "Mo", "Di", "Mi", "Do", "Fr", "Sa"];

    function pad(n) { return (n < 10 ? "0" : "") + n; }

    // "2026-09-20 12:00:00" as "20.9.26 12:00 Uhr", or "20.9.2026 12:00 Uhr" when long
    function date(text, long, clock) {
        var m = /^(\d{4})-(\d\d)-(\d\d)[ T](\d\d):(\d\d)/.exec(text || "");
        if (!m) return "";
        return parseInt(m[3], 10) + "." + parseInt(m[2], 10) + "." + (long ? m[1] : m[1].slice(2)) + " " + m[4] + ":" + m[5] + " " + clock;
    }

    // Black or white text, whichever reads better on the accent colour
    function onAccent(hex) {
        var n = parseInt(hex.slice(1), 16);
        return ((n >> 16) * 299 + ((n >> 8) & 255) * 587 + (n & 255) * 114) / 1000 > 150 ? "#000000" : "#ffffff";
    }

    function inline(text) {
        return text.split("**").map(function (part, i) { return i % 2 ? { text: part, bold: true } : part; }).filter(function (part) { return part !== ""; });
    }

    // Blank line = paragraph, **bold**, "# " heading, "- " list item
    function body(text) {
        var out = [];
        String(text || "").replace(/\r/g, "").split(/\n\s*\n/).forEach(function (block) {
            var lines = block.split("\n").filter(function (line) { return line.trim() !== ""; });
            var plain = [], items = [];
            function flush() {
                if (plain.length) out.push({ text: inline(plain.join("\n")), margin: [0, 0, 0, 10] });
                if (items.length) out.push({ ul: items.map(function (item) { return { text: inline(item) }; }), margin: [0, 0, 0, 10] });
                plain = [];
                items = [];
            }
            lines.forEach(function (line) {
                if (/^# /.test(line)) {
                    flush();
                    out.push({ text: inline(line.slice(2)), fontSize: 13, bold: true, margin: [0, 4, 0, 4] });
                } else if (/^- /.test(line)) {
                    if (plain.length) flush();
                    items.push(line.slice(2));
                } else {
                    if (items.length) flush();
                    plain.push(line);
                }
            });
            flush();
        });
        return out;
    }

    function pageTitle(title, heading, first) {
        var out = [{ text: title, fontSize: 20, bold: true, pageBreak: first ? undefined : "before" }, { text: heading, fontSize: 20, margin: [0, 0, 0, 8] }];
        return out;
    }

    function line() {
        return { canvas: [{ type: "line", x1: 0, y1: 0, x2: PAGE_WIDTH, y2: 0, lineWidth: 0.5, lineColor: LINE }], margin: [0, 8, 0, 8] };
    }

    function cover(data, t) {
        var out = [
            { text: t.title, fontSize: 24, bold: true, margin: [0, 50, 0, 0] },
            { text: data.job.heading, fontSize: 18, margin: [0, 0, 0, 12] },
            line(), { text: t.general, fontSize: 11 }, line(), { text: t.details, fontSize: 11 }
        ];
        data.fields.forEach(function (field) {
            out.push({ text: field.projectsCrewmailFields_title, fontSize: 8, margin: [30, 3, 0, 0] });
        });
        out.push(line(), { text: t.schedule, fontSize: 11 });
        return out;
    }

    function general(data, t) {
        var job = data.job;
        var rows = [
            [t.projectLead, job.projectLead],
            [t.production, job.heading.replace(" | ", " ")],
            [t.period, [date(job.start, true, t.clock), date(job.end, true, t.clock)].filter(Boolean).join(" - ")],
            [t.client, job.client],
            [t.venue, job.venue]
        ].filter(function (row) { return row[1]; });
        return pageTitle(t.general, "", false).slice(0, 1).concat([{
            margin: [0, 8, 0, 0],
            table: { widths: [150, "*"], body: rows.map(function (row) { return [{ text: row[0], fontSize: 8 }, { text: row[1], fontSize: 8 }]; }) },
            layout: {
                hLineWidth: function (i, node) { return i === 0 || i === node.table.body.length ? 0 : 0.5; },
                hLineColor: function () { return LINE; },
                vLineWidth: function (i) { return i === 1 ? 0.5 : 0; },
                vLineColor: function () { return "#999999"; },
                paddingTop: function () { return 5; }, paddingBottom: function () { return 5; }
            }
        }]);
    }

    function fieldPages(data, t) {
        var out = [];
        data.fields.forEach(function (field) {
            out = out.concat(pageTitle(t.details, data.job.heading, false));
            out.push({ text: (field.projectsCrewmailFields_title || "").toUpperCase(), fontSize: 8, bold: true, margin: [0, 0, 0, 2] });
            out = out.concat(body(field.projectsCrewmailFields_body).map(function (block) {
                block.fontSize = block.fontSize || 8;
                return block;
            }));
        });
        return out;
    }

    /* ---- The timeline ---- */
    function parse(value) {
        var m = /^(\d{4})-(\d\d)-(\d\d)[ T](\d\d):(\d\d)/.exec(value || "");
        return m ? new Date(+m[1], m[2] - 1, +m[3], +m[4], +m[5]) : null;
    }
    function hm(d) { return pad(d.getHours()) + ":" + pad(d.getMinutes()); }
    function dm(d) { return d.getDate() + "." + (d.getMonth() + 1) + "."; }
    function sameDay(a, b) { return a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate(); }
    function times(start, end) {
        var s = parse(start), e = parse(end);
        return sameDay(s, e) ? hm(s) + "–" + hm(e) : dm(s) + " " + hm(s) + " – " + dm(e) + " " + hm(e);
    }

    // Items into as few lanes as they fit without overlapping
    function pack(items) {
        var lanes = [];
        items.slice().sort(function (a, b) { return a.x - b.x; }).forEach(function (item) {
            for (var i = 0; i < lanes.length; i++) if (lanes[i].end <= item.x + 0.0001) { lanes[i].items.push(item); lanes[i].end = item.x + item.w; return; }
            lanes.push({ end: item.x + item.w, items: [item] });
        });
        return lanes.map(function (lane) { return lane.items; });
    }

    /**
     * Places a timeline ({from, to, periods, rows}) zoomed to its time span: positions (x) and widths (w) are fractions
     * of the track. null when there is nothing to show
     */
    function layout(timeline) {
        var from = parse(timeline && timeline.from), to = parse(timeline && timeline.to);
        if (!from || !to) return null;
        if (to <= from) to = new Date(from.getTime() + 3600000);
        var hours = (to - from) / 3600000;
        var step = [1, 2, 3, 4, 6, 12, 24, 48, 168, 336, 720].filter(function (s) { return hours / s <= 12; })[0] || 2160;
        // Whole steps, on the clock or at midnight
        var start = new Date(from.getFullYear(), from.getMonth(), from.getDate(), step < 24 ? Math.floor(from.getHours() / step) * step : 0);
        function next(d) { return step < 24 ? new Date(d.getFullYear(), d.getMonth(), d.getDate(), d.getHours() + step) : new Date(d.getFullYear(), d.getMonth(), d.getDate() + step / 24); }
        var marks = [start];
        while (marks[marks.length - 1] < to) marks.push(next(marks[marks.length - 1]));
        var end = marks[marks.length - 1], span = end - start;
        function place(a, b) {
            var x = Math.max(0, (parse(a) - start) / span);
            return { x: x, w: Math.max(0.003, Math.min(1, (parse(b) - start) / span) - x) };
        }
        return {
            ticks: marks.slice(0, -1).map(function (d, i) {
                var day = DAY_NAMES[d.getDay()] + " " + dm(d);
                var label = step >= 24 ? day : hm(d);
                return { x: (d - start) / span, label: label, day: step < 24 && (i === 0 || !sameDay(d, marks[i - 1])) ? day : "" };
            }),
            bands: (timeline.periods || []).map(function (p, i) {
                return Object.assign({ name: p.name, colour: BANDS[i % BANDS.length], title: p.name + " " + times(p.start, p.end) }, place(p.start, p.end));
            }),
            rows: (timeline.rows || []).map(function (row) {
                return {
                    name: row.name, open: !!row.open, vehicle: !!row.vehicle,
                    lanes: pack(row.bars.map(function (bar) {
                        return Object.assign({ label: bar.label, times: times(bar.start, bar.end), colour: bar.colour || "#6c757d", planned: !!bar.planned }, place(bar.start, bar.end));
                    }))
                };
            })
        };
    }

    function esc(text) { return String(text).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;"); }

    /** The timeline as HTML for the job page */
    function timelineHtml(timeline) {
        var tl = layout(timeline);
        if (!tl) return "";
        var pc = function (n) { return (n * 100).toFixed(3) + "%"; };
        var box = function (item) { return "left:" + pc(item.x) + ";width:" + pc(item.w); };
        var bands = tl.bands.map(function (b) { return '<div class="tl-band" style="' + box(b) + ';background:' + b.colour + '" title="' + esc(b.title) + '"></div>'; }).join("");
        var grid = tl.ticks.map(function (t) { return '<div class="tl-line" style="left:' + pc(t.x) + '"></div>'; }).join("");
        var html = '<div class="tl-row tl-head"><div class="tl-label"><b>Person / vehicle</b></div><div class="tl-track">' +
            pack(tl.bands).map(function (lane) {
                return '<div class="tl-lane">' + lane.map(function (b) { return '<div class="tl-bar tl-period" style="' + box(b) + ';background:' + b.colour + '" title="' + esc(b.title) + '">' + esc(b.name) + '</div>'; }).join("") + '</div>';
            }).join("") +
            '<div class="tl-ticks">' + tl.ticks.map(function (t) { return '<span style="left:' + pc(t.x) + '">' + esc(t.label) + (t.day ? '<small>' + esc(t.day) + '</small>' : "") + '</span>'; }).join("") + '</div></div></div>';
        tl.rows.forEach(function (row) {
            html += '<div class="tl-row' + (row.open ? " is-open" : "") + '"><div class="tl-label" title="' + esc(row.name) + '"><i class="fas ' + (row.vehicle ? "fa-truck" : "fa-user") + ' fa-fw text-muted mr-1"></i>' + esc(row.name) + '</div><div class="tl-track">' + bands + grid +
                row.lanes.map(function (lane) {
                    return '<div class="tl-lane">' + lane.map(function (b) {
                        var text = b.label + " " + b.times;
                        return '<div class="tl-bar' + (b.planned ? " is-planned" : "") + '" style="' + box(b) + ';background-color:' + esc(b.colour) + ';color:' + onAccent(b.colour) + '" title="' + esc(text) + '">' + esc(text) + '</div>';
                    }).join("") + '</div>';
                }).join("") + '</div></div>';
        });
        if (!tl.rows.length) html += '<div class="tl-empty">Nobody and nothing is booked yet.</div>';
        return html;
    }

    // The schedule's pages: the same layout drawn as vectors, the rows shared out over as many landscape pages as needed
    var LABEL = 150, LANE = 14, PAD = 3;
    function textWidth(text, size) { return String(text).length * size * 0.52; }
    function fit(text, width, size) {
        text = String(text);
        if (textWidth(text, size) <= width) return text;
        var keep = Math.floor(width / (size * 0.52)) - 1;
        return keep > 0 ? text.slice(0, keep) + "…" : "";
    }
    function svgText(x, y, text, size, extra) {
        return '<text x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" font-family="Roboto" font-size="' + size + '" ' + (extra || "") + '>' + esc(text) + '</text>';
    }
    function svgRect(x, y, w, h, fill, extra) {
        return '<rect x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + Math.max(0.5, w).toFixed(1) + '" height="' + h.toFixed(1) + '" fill="' + esc(fill) + '" ' + (extra || "") + '/>';
    }
    function rowHeight(row) { return Math.max(1, row.lanes.length) * LANE + PAD; }

    function timelineSvg(tl, rows, heading) {
        var track = LANDSCAPE_WIDTH - LABEL, bandLanes = pack(tl.bands);
        var head = bandLanes.length * 13 + 22;
        var height = head + rows.reduce(function (sum, row) { return sum + rowHeight(row); }, 0);
        var at = function (x) { return LABEL + x * track; };
        var out = [];
        bandLanes.forEach(function (lane, i) {
            lane.forEach(function (b) {
                out.push(svgRect(at(b.x), i * 13, b.w * track, 12, b.colour), svgText(at(b.x) + 3, i * 13 + 8.5, fit(b.name, b.w * track - 6, 7), 7, 'font-weight="bold" fill="#000000"'));
            });
        });
        out.push(svgText(3, head - 9, heading, 7, 'font-weight="bold" fill="#000000"'));
        tl.ticks.forEach(function (t) {
            out.push(svgText(at(t.x) + 2, head - (t.day ? 12 : 8), t.label, 7, 'fill="#333333"'));
            if (t.day) out.push(svgText(at(t.x) + 2, head - 4, t.day, 6, 'fill="#777777"'));
        });
        var y = head;
        rows.forEach(function (row, i) {
            var h = rowHeight(row);
            if (i % 2) out.push(svgRect(0, y, LABEL, h, ROW));
            tl.bands.forEach(function (b) { out.push(svgRect(at(b.x), y, b.w * track, h, b.colour, 'fill-opacity="0.45"')); });
            // Grid lines go under the bars and their texts
            tl.ticks.forEach(function (t) { out.push('<line x1="' + at(t.x).toFixed(1) + '" y1="' + y + '" x2="' + at(t.x).toFixed(1) + '" y2="' + (y + h) + '" stroke="#cccccc" stroke-width="0.4"/>'); });
            out.push(svgText(3, y + 10, fit(row.name, LABEL - 8, 7.5), 7.5, row.open ? 'font-style="italic" fill="#777777"' : 'font-weight="bold" fill="#000000"'));
            row.lanes.forEach(function (lane, l) {
                var top = y + PAD / 2 + l * LANE, used = 0;
                lane.forEach(function (b, j) {
                    var x = b.x * track, w = b.w * track, text = b.label + " " + b.times, size = 6.5, need = textWidth(text, size) + 4;
                    var free = (lane[j + 1] ? lane[j + 1].x * track : track) - (x + w);
                    out.push(svgRect(LABEL + x, top + 1, w, LANE - 2, b.colour, 'rx="2"' + (row.open ? ' fill-opacity="0.45"' : "")));
                    var ink = row.open ? "#000000" : onAccent(b.colour);
                    // The times in the bar, else beside it, else as much as fits
                    if (need <= w) out.push(svgText(LABEL + x + 2.5, top + 9.5, text, size, 'fill="' + ink + '"'));
                    else if (need <= free) out.push(svgText(LABEL + x + w + 3, top + 9.5, text, size, 'fill="#000000"'));
                    else if (need <= x - used) out.push(svgText(LABEL + x - need + 1, top + 9.5, text, size, 'fill="#000000"'));
                    else out.push(svgText(LABEL + x + 2.5, top + 9.5, fit(text, w - 4, size), size, 'fill="' + ink + '"'));
                    used = x + w + (need > w && need <= free ? need : 0);
                });
            });
            y += h;
            out.push('<line x1="0" y1="' + y + '" x2="' + LANDSCAPE_WIDTH + '" y2="' + y + '" stroke="' + LINE + '" stroke-width="0.5"/>');
        });
        tl.ticks.forEach(function (t) { out.push('<line x1="' + at(t.x).toFixed(1) + '" y1="' + (head - 18) + '" x2="' + at(t.x).toFixed(1) + '" y2="' + head + '" stroke="#999999" stroke-width="0.4"/>'); });
        out.push('<line x1="0" y1="' + head + '" x2="' + LANDSCAPE_WIDTH + '" y2="' + head + '" stroke="#999999" stroke-width="0.6"/>');
        return '<svg xmlns="http://www.w3.org/2000/svg" width="' + LANDSCAPE_WIDTH + '" height="' + height + '" viewBox="0 0 ' + LANDSCAPE_WIDTH + ' ' + height + '">' + out.join("") + '</svg>';
    }

    function schedule(data, t) {
        var tl = layout(data.timeline);
        var title = function () {
            var out = pageTitle(t.schedule, data.job.heading, false);
            out[0].pageOrientation = "landscape";
            return out;
        };
        if (!tl) return title().concat([{ text: "Es sind noch keine Zeiten angelegt.", fontSize: 8, italics: true, color: "#777777" }]);
        // The periods with their times, three next to each other
        var periods = data.timeline.periods || [], legend = [];
        for (var i = 0; i < periods.length; i += 3) {
            legend.push({
                columns: [0, 1, 2].map(function (n) {
                    var p = periods[i + n];
                    return { width: "*", fontSize: 7.5, text: p ? [{ text: p.name + ": ", bold: true }, date(p.start, false, t.clock) + " – " + date(p.end, false, t.clock)] : "" };
                }), columnGap: 8, margin: [0, 0, 0, 2]
            });
        }
        // Rows per page: the page's height less its margins, title, legend and the timeline's head
        var pages = [[]], used = 0, head = pack(tl.bands).length * 13 + 22;
        var room = function () { return 415 - head - (pages.length === 1 ? legend.length * 12 + 6 : 0); };
        tl.rows.forEach(function (row) {
            if (used + rowHeight(row) > room() && pages[pages.length - 1].length) { pages.push([]); used = 0; }
            pages[pages.length - 1].push(row);
            used += rowHeight(row);
        });
        var out = [];
        pages.forEach(function (rows, i) {
            out = out.concat(title());
            if (i === 0) out = out.concat(legend);
            out.push({ svg: timelineSvg(tl, rows, t.dates), width: LANDSCAPE_WIDTH, margin: [0, 6, 0, 0] });
        });
        return out;
    }

    // The business's accent colour on the page titles (the largest texts), darkened by the server when it is too light
    function colourTitles(content, ink) {
        if (ink) content.forEach(function (block) { if (block.fontSize >= 18) block.color = ink; });
        return content;
    }

    function docDefinition(data) {
        var t = data.settings.texts;
        var content = cover(data, t).concat(general(data, t), fieldPages(data, t));
        content = colourTitles(content.concat(schedule(data, t)), data.settings.ink);
        return {
            pageSize: "A4",
            pageOrientation: "portrait",
            pageMargins: [40, 50, 40, 50],
            info: { title: data.job.fileName.replace(/\.pdf$/, "").replace(/_/g, " ") },
            defaultStyle: { fontSize: 9 },
            header: { text: t.confidential, fontSize: 7, margin: [42, 22, 40, 0] },
            footer: data.logo ? { image: data.logo, fit: [60, 34], alignment: "right", margin: [0, 0, 40, 10] } : undefined,
            content: content
        };
    }

    // The template's job, for the preview in the document settings
    function sample(settings) {
        var t = settings.texts;
        var periods = [
            { name: "Aufbauzeitraum", start: "2026-09-20 12:00:00", end: "2026-09-20 15:00:00" },
            { name: "Veranstaltungszeitraum", start: "2026-09-20 15:00:00", end: "2026-09-20 18:15:00" },
            { name: "Abbauzeitraum", start: "2026-09-20 18:15:00", end: "2026-09-20 23:59:00" }
        ];
        return {
            settings: settings,
            logo: null,
            job: {
                number: "2609-01", name: "120 Jahre Pauli Jazznacht", heading: "2609-01 | 120 Jahre Pauli Jazznacht", projectLead: "Johannes Hartlepp",
                start: periods[0].start, end: periods[2].end, client: "St. Pauli Matthäus Gemeinde", venue: "St. Paulikirche\nJasperallee 35C\n38102 BS",
                fileName: "Crewmail_2609-01_120_Jahre_Pauli_Jazznacht.pdf"
            },
            fields: [{
                projectsCrewmailFields_id: 1, projectsCrewmailFields_title: t.firstField,
                projectsCrewmailFields_body: "Moin,\nzum 120 Jahre Jubiläum der Paulikirche spielt die Jazzkantine, was wir technisch umsetzen.\n\n**Zeitübersicht 20.9.2026:**\nCa. 12:00 Uhr Aufbaubeginn\n15:00 Uhr Soundcheck\n17:00 Uhr Show\n\n# PA\n- 2x HK Audio Linear 3 Top\n- 2x HK Audio Linear 3 Sub\n- 3x Electro Voice Wedge Monitor"
            }],
            timeline: {
                from: periods[0].start, to: periods[2].end, periods: periods,
                rows: [
                    { name: "Johannes Hartlepp", bars: [{ label: "Projektleiter:In", start: "2026-09-20 12:00:00", end: "2026-09-20 23:59:00", colour: "#2980b9" }] },
                    { name: "Aaron Borggrefe", bars: [{ label: "Fachhelfer:In", start: "2026-09-20 12:00:00", end: "2026-09-20 23:59:00", colour: "#2980b9" }] },
                    { name: "Johannes Bosse", bars: [{ label: "Tonoperator:In", start: "2026-09-20 15:00:00", end: "2026-09-20 18:15:00", colour: "#2980b9" }, { label: "Tontechniker:In", start: "2026-09-20 18:15:00", end: "2026-09-20 23:59:00", colour: "#2980b9" }] },
                    { name: t.open, open: true, bars: [{ label: "Fachhelfer:In", start: "2026-09-20 12:00:00", end: "2026-09-20 15:00:00", colour: "#2980b9" }] },
                    { name: t.vehicle, vehicle: true, bars: [{ label: "Material", start: "2026-09-20 12:00:00", end: "2026-09-20 13:30:00", colour: "#16a085" }] }
                ]
            },
            periods: [], recipients: [], versions: 0, changedSinceLast: false, canEdit: false
        };
    }

    return { docDefinition: docDefinition, sample: sample, layout: layout, timelineHtml: timelineHtml };
})();
