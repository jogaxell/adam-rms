/*
 * The Crewmail PDF (pdfmake 0.2.6): window.CrewmailPdf.docDefinition(data) lays out the answer of api/projects/crewmail/data.php,
 * CrewmailPdf.sample(settings) gives a made-up job for the preview in the document settings.
 */
window.CrewmailPdf = (function () {
    var LINE = "#cccccc", ROW = "#f6f6f6", HEAD = "#d9d9d9", PAGE_WIDTH = 761;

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
            table: { widths: [150, 300], body: rows.map(function (row) { return [{ text: row[0], fontSize: 8 }, { text: row[1], fontSize: 8 }]; }) },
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

    function schedule(data, table, t) {
        var accent = data.settings.accent, ink = onAccent(accent), count = table.periods.length;
        var small = function (text, extra) { return Object.assign({ text: text, fontSize: 7, margin: [0, 1, 0, 1] }, extra || {}); };
        var body = [[small(t.dates, { bold: true, fillColor: HEAD })]
            .concat(table.periods.map(function (p) { return small(p.name, { bold: true, fillColor: accent, color: ink }); }))];
        if (count) {
            [[t.from, "start"], [t.to, "end"]].forEach(function (pair) {
                body.push([small(pair[0], { bold: true, fillColor: HEAD })].concat(table.periods.map(function (p) {
                    return small(date(p[pair[1]], false, t.clock), { fillColor: HEAD });
                })));
            });
        }
        table.rows.forEach(function (row, i) {
            var fill = i % 2 ? ROW : undefined;
            var name = small(row.name, { bold: !row.open, italics: !!row.open, color: row.open ? "#777777" : undefined, fillColor: fill });
            body.push([name].concat(row.cells.map(function (cell) {
                return small(cell, { fillColor: fill, italics: !!row.open, color: row.open ? "#777777" : undefined });
            })));
        });
        var widths = [130].concat(table.periods.map(function () { return "*"; }));
        var out = pageTitle(t.schedule, data.job.heading, false);
        out.push({
            table: { headerRows: count ? 3 : 1, dontBreakRows: true, widths: widths, body: body },
            layout: { hLineWidth: function () { return 0.5; }, vLineWidth: function () { return 0.5; }, hLineColor: function () { return LINE; }, vLineColor: function () { return LINE; } }
        });
        if (!count) out.push({ text: "Es sind noch keine Zeiträume angelegt.", fontSize: 8, italics: true, color: "#777777", margin: [0, 6, 0, 0] });
        return out;
    }

    function docDefinition(data) {
        var t = data.settings.texts;
        var content = cover(data, t).concat(general(data, t), fieldPages(data, t));
        data.tables.forEach(function (table) { content = content.concat(schedule(data, table, t)); });
        return {
            pageSize: "A4",
            pageOrientation: "landscape",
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
            tables: [{
                periods: periods,
                rows: [
                    { name: "Johannes Hartlepp", vehicle: false, open: false, cells: ["Projektleiter:In", "Projektleiter:In", "Projektleiter:In"] },
                    { name: "Aaron Borggrefe", vehicle: false, open: false, cells: ["Fachhelfer:In", "Fachhelfer:In", "Fachhelfer:In"] },
                    { name: "Johannes Bosse", vehicle: false, open: false, cells: ["", "Tonoperator:In " + t.after + " 15:00 " + t.clock, "Tontechniker:In"] },
                    { name: t.open, vehicle: false, open: true, cells: ["Fachhelfer:In", "", "Fachhelfer:In"] }
                ]
            }],
            periods: [], recipients: [], versions: 0, changedSinceLast: false, canEdit: false
        };
    }

    return { docDefinition: docDefinition, sample: sample };
})();
