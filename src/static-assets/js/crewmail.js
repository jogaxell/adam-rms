/*
 * The Crewmail PDF (pdfmake 0.2.6): window.CrewmailPdf.docDefinition(data) lays out the answer of api/projects/crewmail/data.php,
 * CrewmailPdf.sample(settings) gives a made-up job for the preview in the document settings.
 * The schedule is a timeline like the dashboard's, with the sub-jobs' in groups below: CrewmailPdf.layout() places it,
 * timelineHtml() draws it on the job page a month at a time (with the styles of dashboardTimelineStyle.twig) and the PDF
 * draws it as vectors, zoomed to the job or, when that is longer than a week, a week to a page.
 * All pages are portrait except the schedule's, which are landscape.
 */
window.CrewmailPdf = (function () {
    var LINE = "#cccccc", ROW = "#f6f6f6", PAGE_WIDTH = 515, LANDSCAPE_WIDTH = 761;
    var BANDS = ["#dbe7f5", "#fbeecb", "#e0f0dc", "#f1e0f2"];
    var DAY_NAMES = ["So", "Mo", "Di", "Mi", "Do", "Fr", "Sa"];

    function pad(n) { return (n < 10 ? "0" : "") + n; }

    // "2026-09-20 12:00:00" as "20.09.26 12:00 Uhr", or "20.09.2026 12:00 Uhr" when long
    function date(text, long, clock) {
        var m = /^(\d{4})-(\d\d)-(\d\d)[ T](\d\d):(\d\d)/.exec(text || "");
        if (!m) return "";
        return m[3] + "." + m[2] + "." + (long ? m[1] : m[1].slice(2)) + " " + m[4] + ":" + m[5] + " " + clock;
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
        (data.sections || []).forEach(function (section) {
            out.push({ text: section.name, fontSize: 8, margin: [30, 3, 0, 0] });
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

    // A section for each sub-job: its name and dates, venue and texts
    function subJobPages(data, t) {
        var out = [];
        (data.sections || []).forEach(function (section, i) {
            if (i === 0) out = out.concat(pageTitle(t.details, data.job.heading, false));
            var when = [date(section.start, true, t.clock), date(section.end, true, t.clock)].filter(Boolean).join(" - ");
            out.push({ text: section.name, fontSize: 13, bold: true, margin: [0, i ? 14 : 0, 0, 2], headlineLevel: 1 });
            if (when) out.push({ text: t.period + ": " + when, fontSize: 8, margin: [0, 0, 0, 2] });
            if (section.venue) out.push({ text: t.venue + ": " + section.venue.replace(/\n/g, ", "), fontSize: 8, margin: [0, 0, 0, 2] });
            section.fields.forEach(function (field) {
                out.push({ text: (field.title || "").toUpperCase(), fontSize: 8, bold: true, margin: [0, 6, 0, 2] });
                out = out.concat(body(field.body).map(function (block) {
                    block.fontSize = block.fontSize || 8;
                    return block;
                }));
            });
        });
        return out;
    }

    /* ---- The timeline ---- */
    function parse(value) {
        var m = /^(\d{4})-(\d\d)-(\d\d)[ T](\d\d):(\d\d)/.exec(value || "");
        return m ? new Date(+m[1], m[2] - 1, +m[3], +m[4], +m[5]) : null;
    }
    function hm(d) { return pad(d.getHours()) + ":" + pad(d.getMinutes()); }
    function dm(d) { return pad(d.getDate()) + "." + pad(d.getMonth() + 1) + "."; }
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
     * Places a timeline ({from, to, periods, rows, groups}) zoomed to its time span: positions (x) and widths (w) are
     * fractions of the track. null when there is nothing to show. `window` ({from, to: Date, step: hours}) places it in a
     * stretch of time instead, leaving out what isn't in it. groups are the sub-jobs', each with its own periods and rows
     */
    function layout(timeline, window_) {
        var from = window_ ? window_.from : parse(timeline && timeline.from), to = window_ ? window_.to : parse(timeline && timeline.to);
        if (!from || !to) return null;
        if (to <= from) to = new Date(from.getTime() + 3600000);
        var hours = (to - from) / 3600000;
        var step = window_ ? window_.step : [1, 2, 3, 4, 6, 12, 24, 48, 168, 336, 720].filter(function (s) { return hours / s <= 12; })[0] || 2160;
        // Whole steps, on the clock or at midnight
        var start = window_ ? from : new Date(from.getFullYear(), from.getMonth(), from.getDate(), step < 24 ? Math.floor(from.getHours() / step) * step : 0);
        function next(d) { return step < 24 ? new Date(d.getFullYear(), d.getMonth(), d.getDate(), d.getHours() + step) : new Date(d.getFullYear(), d.getMonth(), d.getDate() + step / 24); }
        var marks = [start];
        while (marks[marks.length - 1] < to) marks.push(next(marks[marks.length - 1]));
        var end = marks[marks.length - 1], span = end - start;
        function shown(item) { return parse(item.end) > start && parse(item.start) < end; }
        function place(a, b) {
            var x = Math.max(0, (parse(a) - start) / span);
            return { x: x, w: Math.max(0.003, Math.min(1, (parse(b) - start) / span) - x) };
        }
        function bands(periods) {
            return (periods || []).map(function (p, i) { return { p: p, colour: BANDS[i % BANDS.length] }; }).filter(function (b) { return shown(b.p); }).map(function (b) {
                return Object.assign({ name: b.p.name, colour: b.colour, title: b.p.name + " " + times(b.p.start, b.p.end) }, place(b.p.start, b.p.end));
            });
        }
        function rows(list) {
            return (list || []).map(function (row) {
                return {
                    name: row.name, open: !!row.open, vehicle: !!row.vehicle,
                    lanes: pack(row.bars.filter(shown).map(function (bar) {
                        return Object.assign({ label: bar.label, times: times(bar.start, bar.end), colour: bar.colour || "#6c757d", planned: !!bar.planned }, place(bar.start, bar.end));
                    }))
                };
            }).filter(function (row) { return row.lanes.length; });
        }
        return {
            ticks: marks.slice(0, -1).map(function (d, i) {
                var day = DAY_NAMES[d.getDay()] + " " + dm(d);
                // In a stretch of days, midnight is named by its day
                if (window_) return { x: (d - start) / span, label: step >= 24 || d.getHours() === 0 ? day : hm(d), day: "", midnight: d.getHours() === 0, weekend: d.getDay() % 6 === 0, width: (next(d) - d) / span };
                return { x: (d - start) / span, label: step >= 24 ? day : hm(d), day: step < 24 && (i === 0 || !sameDay(d, marks[i - 1])) ? day : "", midnight: d.getHours() === 0 };
            }),
            bands: bands(timeline.periods),
            rows: rows(timeline.rows),
            groups: (timeline.groups || []).map(function (group) {
                return { name: group.name, projects_id: group.projects_id, bands: bands(group.periods), rows: rows(group.rows) };
            }).filter(function (group) { return group.rows.length || group.bands.length; })
        };
    }

    function esc(text) { return String(text).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;"); }

    /**
     * The timeline as HTML for the job page. options: window (see layout()), trackPx its width, link(projects_id) for a sub-job's address
     */
    function timelineHtml(timeline, options) {
        options = options || {};
        var tl = layout(timeline, options.window);
        if (!tl) return "";
        var pc = function (n) { return (n * 100).toFixed(3) + "%"; };
        var box = function (item) { return "left:" + pc(item.x) + ";width:" + pc(item.w); };
        var shade = function (list) { return list.map(function (b) { return '<div class="tl-band" style="' + box(b) + ';background:' + b.colour + '" title="' + esc(b.title) + '"></div>'; }).join(""); };
        var grid = tl.ticks.map(function (t) {
            // A weekend day is shaded as a whole
            var weekend = t.weekend && t.midnight ? '<div class="tl-weekend" style="left:' + pc(t.x) + ';width:' + pc(t.width * 24 / options.window.step) + '"></div>' : "";
            return weekend + '<div class="tl-line' + (t.midnight ? " is-midnight" : "") + '" style="left:' + pc(t.x) + '"></div>';
        }).join("");
        function periodLanes(list) {
            return pack(list).map(function (lane) {
                return '<div class="tl-lane">' + lane.map(function (b) { return '<div class="tl-bar tl-period" style="' + box(b) + ';background:' + b.colour + '" title="' + esc(b.title) + '"><span class="tl-text">' + esc(b.name) + '</span></div>'; }).join("") + '</div>';
            }).join("");
        }
        function personRows(rows, bands) {
            var back = shade(bands) + grid;
            return rows.map(function (row) {
                return '<div class="tl-row tl-person' + (row.open ? " is-open" : "") + '"><div class="tl-label" title="' + esc(row.name) + '"><i class="fas ' + (row.vehicle ? "fa-truck" : "fa-user") + ' fa-fw text-muted mr-1"></i>' + esc(row.name) + '</div><div class="tl-track">' + back +
                    row.lanes.map(function (lane) {
                        return '<div class="tl-lane">' + lane.map(function (b, j) {
                            var text = b.label + " " + b.times;
                            // A bar too short for its text gets it beside it, when there is room before the next
                            var track = options.trackPx || 0, width = b.w * track, free = ((lane[j + 1] ? lane[j + 1].x : 1) - b.x - b.w) * track;
                            var beside = track && width < 70 && free > 70;
                            return '<div class="tl-bar' + (b.planned ? " is-planned" : "") + '" style="' + box(b) + ';background-color:' + esc(b.colour) + ';color:' + onAccent(b.colour) + '" title="' + esc(text) + '">' + (beside ? "" : '<span class="tl-text">' + esc(text) + '</span>') + '</div>' +
                                (beside ? '<span class="tl-beside" style="left:calc(' + pc(b.x + b.w) + ' + 3px);max-width:' + Math.floor(Math.min(220, free - 6)) + 'px" title="' + esc(text) + '">' + esc(text) + '</span>' : "");
                        }).join("") + '</div>';
                    }).join("") + '</div></div>';
            }).join("");
        }
        var html = '<div class="tl-row tl-head"><div class="tl-label"><b>Person / vehicle</b></div><div class="tl-track">' + periodLanes(tl.bands) +
            '<div class="tl-ticks">' + tl.ticks.map(function (t) { return '<span class="' + (t.midnight ? "is-midnight" : "") + '" style="left:' + pc(t.x) + '">' + esc(t.label) + (t.day ? '<small>' + esc(t.day) + '</small>' : "") + '</span>'; }).join("") + '</div></div></div>';
        html += personRows(tl.rows, tl.bands);
        tl.groups.forEach(function (group) {
            var name = options.link ? '<a href="' + esc(options.link(group.projects_id)) + '">' + esc(group.name) + '</a>' : esc(group.name);
            html += '<div class="tl-row tl-group"><div class="tl-label" title="Sub-job ' + esc(group.name) + '"><i class="fas fa-level-up-alt fa-rotate-90 fa-fw mr-1"></i>' + name + '</div><div class="tl-track">' + grid + periodLanes(group.bands) + '</div></div>';
            html += personRows(group.rows, group.bands);
        });
        if (!tl.rows.length && !tl.groups.length) html += '<div class="tl-empty">' + (options.window ? "Nobody and nothing is booked this month." : "Nobody and nothing is booked yet.") + '</div>';
        return html;
    }

    // The schedule's pages: the same layout drawn as vectors, the rows shared out over as many landscape pages as needed.
    // A job of more than WRAP days is cut into stretches of that many, each on pages of its own at the same scale
    var LABEL = 150, LANE = 14, PAD = 3, WRAP = 7;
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
    // An item of a page is a person's or vehicle's row, or a sub-job's heading with its periods ({group})
    function rowHeight(item) { return item.group ? Math.max(1, pack(item.group.bands).length) * 13 + PAD + 2 : Math.max(1, item.row.lanes.length) * LANE + PAD; }
    function headHeight(tl) { return pack(tl.bands).length * 13 + 22; }

    function timelineSvg(tl, items, heading, stretch) {
        var track = LANDSCAPE_WIDTH - LABEL, bandLanes = pack(tl.bands);
        var head = headHeight(tl);
        var height = head + items.reduce(function (sum, item) { return sum + rowHeight(item); }, 0);
        var at = function (x) { return LABEL + x * track; };
        var out = [];
        function periodBars(list, y) {
            pack(list).forEach(function (lane, i) {
                lane.forEach(function (b, j) {
                    // A short period's name goes beside it when there is room
                    var w = b.w * track, need = textWidth(b.name, 7) + 8, free = (lane[j + 1] ? lane[j + 1].x * track : track) - b.x * track - w;
                    var beside = need > w && need <= free;
                    out.push(svgRect(at(b.x), y + i * 13, w, 12, b.colour), svgText(at(b.x) + (beside ? w + 3 : 3), y + i * 13 + 8.5, beside ? b.name : fit(b.name, w - 6, 7), 7, 'font-weight="bold" fill="#000000"'));
                });
            });
        }
        function gridLine(t, y1, y2) { out.push('<line x1="' + at(t.x).toFixed(1) + '" y1="' + y1 + '" x2="' + at(t.x).toFixed(1) + '" y2="' + y2 + '" stroke="#cccccc" stroke-width="0.4"/>'); }
        periodBars(tl.bands, 0);
        out.push(svgText(3, head - (stretch ? 12 : 9), heading, 7, 'font-weight="bold" fill="#000000"'));
        if (stretch) out.push(svgText(3, head - 4, stretch, 6.5, 'fill="#555555"'));
        tl.ticks.forEach(function (t) {
            out.push(svgText(at(t.x) + 2, head - (t.day ? 12 : 8), t.label, 7, 'fill="#333333"'));
            if (t.day) out.push(svgText(at(t.x) + 2, head - 4, t.day, 6, 'fill="#777777"'));
        });
        var y = head, shade = tl.bands, stripe = 0;
        items.forEach(function (item) {
            var h = rowHeight(item);
            if (item.group) {
                out.push(svgRect(0, y, LANDSCAPE_WIDTH, h, "#e8e8e8"));
                out.push(svgText(3, y + 10, fit(item.group.name, LABEL - 8, 7.5) + "", 7.5, 'font-weight="bold" fill="#000000"'));
                if (item.more) out.push(svgText(3, y + 17, "(Fortsetzung)", 5.5, 'fill="#555555"'));
                tl.ticks.forEach(function (t) { gridLine(t, y, y + h); });
                periodBars(item.group.bands, y + 2);
                shade = item.group.bands;
                stripe = 0;
                y += h;
            } else {
                var row = item.row;
                if (stripe++ % 2) out.push(svgRect(0, y, LABEL, h, ROW));
                shade.forEach(function (b) { out.push(svgRect(at(b.x), y, b.w * track, h, b.colour, 'fill-opacity="0.45"')); });
                // Grid lines go under the bars and their texts
                tl.ticks.forEach(function (t) { gridLine(t, y, y + h); });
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
            }
            out.push('<line x1="0" y1="' + y + '" x2="' + LANDSCAPE_WIDTH + '" y2="' + y + '" stroke="' + LINE + '" stroke-width="0.5"/>');
        });
        tl.ticks.forEach(function (t) { out.push('<line x1="' + at(t.x).toFixed(1) + '" y1="' + (head - 18) + '" x2="' + at(t.x).toFixed(1) + '" y2="' + head + '" stroke="#999999" stroke-width="0.4"/>'); });
        out.push('<line x1="0" y1="' + head + '" x2="' + LANDSCAPE_WIDTH + '" y2="' + head + '" stroke="#999999" stroke-width="0.6"/>');
        return '<svg xmlns="http://www.w3.org/2000/svg" width="' + LANDSCAPE_WIDTH + '" height="' + height + '" viewBox="0 0 ' + LANDSCAPE_WIDTH + ' ' + height + '">' + out.join("") + '</svg>';
    }

    // The stretches of time the schedule is cut into: one, zoomed to the job, when it is short enough
    function stretches(timeline) {
        var from = parse(timeline && timeline.from), to = parse(timeline && timeline.to);
        if (!from || !to) return [];
        var first = new Date(from.getFullYear(), from.getMonth(), from.getDate());
        function day(i) { return new Date(first.getFullYear(), first.getMonth(), first.getDate() + i); }
        if (to <= day(WRAP)) return [{ tl: layout(timeline), label: "" }];
        var out = [];
        for (var i = 0; day(i) < to; i += WRAP) {
            var tl = layout(timeline, { from: day(i), to: day(i + WRAP), step: 24 });
            // Weeks with nothing in them (between the load-in and a much later load-out, say) get no page
            if (tl.bands.length || tl.rows.length || tl.groups.length) out.push({ tl: tl, label: dm(day(i)) + " – " + dm(day(i + WRAP - 1)) });
        }
        return out;
    }

    function schedule(data, t) {
        var parts = stretches(data.timeline);
        var title = function () {
            var out = pageTitle(t.schedule, data.job.heading, false);
            out[0].pageOrientation = "landscape";
            return out;
        };
        if (!parts.length) return title().concat([{ text: "Es sind noch keine Zeiten angelegt.", fontSize: 8, italics: true, color: "#777777" }]);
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
        var pages = [];
        parts.forEach(function (part) {
            var head = headHeight(part.tl), used = 0;
            var page = { part: part, items: [] };
            pages.push(page);
            var room = function () { return 415 - head - (pages.length === 1 ? legend.length * 12 + 6 : 0); };
            var turn = function () { page = { part: part, items: [] }; pages.push(page); used = 0; };
            var add = function (item) { page.items.push(item); used += rowHeight(item); };
            part.tl.rows.forEach(function (row) {
                if (used + rowHeight({ row: row }) > room() && page.items.length) turn();
                add({ row: row });
            });
            part.tl.groups.forEach(function (group) {
                // A sub-job's heading stays with its first row, and is repeated when its rows go on to another page
                var heading = { group: group };
                if (used + rowHeight(heading) + (group.rows.length ? rowHeight({ row: group.rows[0] }) : 0) > room() && page.items.length) turn();
                add(heading);
                group.rows.forEach(function (row, n) {
                    if (n && used + rowHeight({ row: row }) > room()) { turn(); add({ group: group, more: true }); }
                    add({ row: row });
                });
            });
        });
        var out = [];
        pages.forEach(function (page, i) {
            out = out.concat(title());
            if (i === 0) out = out.concat(legend);
            var stretch = page.part.label ? page.part.label + " (" + (i + 1) + "/" + pages.length + ")" : "";
            out.push({ svg: timelineSvg(page.part.tl, page.items, t.dates, stretch), width: LANDSCAPE_WIDTH, margin: [0, 6, 0, 0] });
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
        var content = cover(data, t).concat(general(data, t), fieldPages(data, t), subJobPages(data, t));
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
