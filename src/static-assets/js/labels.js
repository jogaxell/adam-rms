/*
 * Labels (fork): draws a label template for an asset, the same way on the screen (SVG) and in the PDF. All lengths are
 * millimetres. The designer (labelDesigner.js) and the print page (labelPrint.js) use it; docs/labels.md has the format.
 *
 * A template: {page: {w, h}, cell: {w, h}, grid: {cols, rows, left, top, gapX, gapY}, dpi, elements: [...]}
 * An element: {kind: code | text | image | box, x, y, w, h, turn: 0 | 90 | 180 | 270, ...}
 */
window.Labels = (function () {
    const FORMATS = {
        CODE_128: {name: "Code 128", writer: "code128"}, CODE_39: {name: "Code 39", writer: "code39"}, CODE_93: {name: "Code 93", writer: "code93", options: {includecheck: true}},
        EAN_13: {name: "EAN-13", writer: "ean13"}, EAN_8: {name: "EAN-8", writer: "ean8"}, UPC_A: {name: "UPC-A", writer: "upca"},
        QR_CODE: {name: "QR code", writer: "qrcode", options: {eclevel: "M"}, square: true}, MICRO_QR_CODE: {name: "Micro QR", writer: "microqrcode", options: {eclevel: "L"}, square: true},
        DATA_MATRIX: {name: "Data Matrix", writer: "datamatrix", square: true}
    };
    const FIELDS = ["Asset ID", "Asset type", "Manufacturer", "Category", "Storage location", "Storage path", "Weight", "Length", "Business", "Field 1", "Field 2", "Field 3", "Field 4", "Field 5"];
    const POINT = 25.4 / 72, LINE = 1.17, CAP = .729, FONT = "LabelSans", SMALLEST = 3;
    const escape = text => String(text).replace(/[&<>"']/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"}[c]));
    const round = value => Math.round(value * 10000) / 10000;

    /* ---- What is loaded once ---- */

    let root = "";
    const scripts = {}, fonts = {};
    function script(file) {
        if (!scripts[file]) scripts[file] = new Promise((resolve, reject) => {
            const element = document.createElement("script");
            element.src = root + "/libs/" + file;
            element.onload = resolve;
            element.onerror = () => { delete scripts[file]; reject(new Error("A part of the label printer could not be loaded. Check your connection.")); };
            document.head.appendChild(element);
        });
        return scripts[file];
    }
    function font(bold) {
        const file = root + "/libs/dejavu-fonts/DejaVuSans" + (bold ? "-Bold" : "") + ".ttf";
        if (!fonts[file]) fonts[file] = fetch(file).then(answer => { if (!answer.ok) throw new Error("The label font could not be loaded"); return answer.arrayBuffer(); });
        return fonts[file];
    }
    /** Everything needed to draw. assets is the address of static-assets */
    async function load(assets) {
        root = assets;
        const [normal, bold] = await Promise.all([font(false), font(true), script("bwip-js/bwip-js.v4.11.4.min.js")]);
        for (const [data, weight] of [[normal, "400"], [bold, "700"]]) {
            const face = new FontFace(FONT, data.slice(0), {weight: weight});
            document.fonts.add(await face.load());
        }
    }

    /* ---- Codes ---- */

    const patterns = new Map();
    /** The code's modules: {count, bars: [[start, width]]} or {count, rows, cells: [[x, y, width]]}. Throws what is wrong with the text */
    function pattern(format, text) {
        const key = format + "|" + text;
        if (!patterns.has(key)) {
            const type = FORMATS[format];
            let made;
            try {
                if (!type) throw new Error("Unknown code type");
                if (text === "") throw new Error("No code");
                const raw = window.bwipjs.raw(Object.assign({bcid: type.writer, text: text}, type.options))[0];
                if (raw.pixs) {
                    const cells = [];
                    for (let y = 0; y < raw.pixy; y++) for (let x = 0; x < raw.pixx; x++) {
                        if (!raw.pixs[y * raw.pixx + x]) continue;
                        const start = x;
                        while (x + 1 < raw.pixx && raw.pixs[y * raw.pixx + x + 1]) x++;
                        cells.push([start, y, x - start + 1]);
                    }
                    const black = (x, y) => x >= 0 && y >= 0 && x < raw.pixx && y < raw.pixy && !!raw.pixs[y * raw.pixx + x];
                    made = {count: raw.pixx, rows: raw.pixy, cells: cells, black: black};
                } else {
                    const bars = [];
                    let at = 0;
                    raw.sbs.forEach((width, i) => { if (i % 2 === 0) bars.push([at, width]); at += width; });
                    // The last entry can be a space
                    made = {count: bars[bars.length - 1][0] + bars[bars.length - 1][1], bars: bars};
                }
            } catch (error) {
                made = {error: text === "" ? "No code" : "\"" + text + "\" can't be a " + (type ? type.name : "code") + (format === "MICRO_QR_CODE" && text.length > 14 ? ": too long" : "")};
            }
            if (patterns.size > 5000) patterns.clear();
            patterns.set(key, made);
        }
        const found = patterns.get(key);
        if (found.error) throw new Error(found.error);
        return found;
    }

    const spreads = new Map();
    /**
     * Bars over exactly `total` printer dots: where each bar and space starts, in whole dots. When a module isn't a whole
     * number of dots, every edge goes to the dot before or after its place, whichever together keep the widths scanners
     * measure (each bar and space, and each bar with the space after it) closest to the right ones
     */
    function spread(key, code, total) {
        key += "|" + total;
        if (!spreads.has(key)) {
            const edges = code.bars.flatMap(([start, width]) => [start, start + width]), last = edges.length - 1, scale = total / code.count;
            const choices = edges.map((edge, i) => i === 0 ? [0] : i === last ? [total] : [...new Set([Math.floor(edge * scale + 1e-9), Math.ceil(edge * scale - 1e-9)])]);
            // The best way to each pair of positions of the last two edges
            let ways = choices[1].filter(at => at > 0).map(at => ({cost: Math.pow(at - edges[1] * scale, 4), before: 0, at: at, from: null}));
            for (let i = 2; i <= last; i++) {
                const best = new Map();
                for (const way of ways) for (const at of choices[i]) {
                    if (at <= way.at) continue;
                    const one = at - way.at - (edges[i] - edges[i - 1]) * scale, two = at - way.before - (edges[i] - edges[i - 2]) * scale;
                    const cost = way.cost + Math.pow(one, 4) + 2 * Math.pow(two, 4), id = way.at + "," + at;
                    if (!best.has(id) || best.get(id).cost > cost) best.set(id, {cost: cost, before: way.at, at: at, from: way});
                }
                ways = [...best.values()];
            }
            const found = [];
            for (let way = ways.reduce((a, b) => b.cost < a.cost ? b : a); way; way = way.from) found.unshift(way.at);
            if (spreads.size > 5000) spreads.clear();
            spreads.set(key, [0].concat(found));
        }
        return spreads.get(key);
    }

    /* ---- Texts ---- */

    /** Fills in {Asset ID} and the others. A separator left standing alone at an end goes with the empty field */
    function fill(text, values) {
        let empty = false;
        const filled = String(text).replace(/\{([^{}]+)\}/g, (whole, name) => {
            if (name !== "Code" && !FIELDS.includes(name)) return whole;
            const value = values[name] === null || values[name] === undefined ? "" : String(values[name]);
            if (value === "") empty = true;
            return value;
        });
        return empty ? filled.split("\n").map(line => line.replace(/^[\s|·,/–-]+|[\s|·,/–-]+$/g, "")).join("\n").trim() : filled;
    }

    const ruler = document.createElement("canvas").getContext("2d");
    function widthOf(text, points, bold) {
        ruler.font = (bold ? "700" : "400") + " 100px " + FONT;
        return ruler.measureText(text).width / 100 * points * POINT;
    }
    function wrap(text, points, bold, width) {
        const lines = [];
        String(text).split("\n").forEach(part => {
            let line = "";
            part.split(/ +/).forEach(word => {
                const longer = line === "" ? word : line + " " + word;
                if (line !== "" && widthOf(longer, points, bold) > width) { lines.push(line); line = word; } else line = longer;
            });
            lines.push(line);
        });
        return lines;
    }
    /** The lines and size at which the text fits its box: as set, or smaller */
    function fit(text, points, bold, width, height) {
        let size = points, lines;
        // A little smaller on one line looks better than two lines
        const whole = String(text).split("\n"), widest = Math.max(...whole.map(line => widthOf(line, points, bold)));
        if (widest > width && widest * .7 <= width) {
            const one = Math.max(SMALLEST, Math.floor(points * width / widest * 2) / 2);
            if (((whole.length - 1) * LINE + CAP) * one * POINT <= height + .01 && whole.every(line => widthOf(line, one, bold) <= width + .01)) return {lines: whole, size: one, smaller: true};
        }
        for (;; size -= .5) {
            lines = wrap(text, size, bold, width);
            const tall = ((lines.length - 1) * LINE + CAP) * size * POINT;
            if (tall <= height + .01 && lines.every(line => widthOf(line, size, bold) <= width + .01)) return {lines: lines, size: size, smaller: size < points};
            if (size - .5 < SMALLEST) break;
        }
        // Not even then: what fits, with an ellipsis
        lines = lines.slice(0, Math.max(1, Math.floor((height / (size * POINT) - CAP) / LINE) + 1)).map(line => {
            if (widthOf(line, size, bold) <= width) return line;
            while (line.length > 1 && widthOf(line + "…", size, bold) > width) line = line.slice(0, -1);
            return line + "…";
        });
        return {lines: lines, size: size, smaller: true, cut: true};
    }

    /* ---- Images: the business logo or one put into the template, ready for a black and white printer ---- */

    const images = new Map();
    const imageKey = element => [element.source, element.mono ? 1 : 0, element.turn || 0].join("|");
    async function prepareImages(design, logo) {
        for (const element of design.elements.filter(element => element.kind === "image")) {
            const key = imageKey(element), source = element.source === "logo" ? logo : element.source;
            if (images.has(key) || !source) continue;
            try {
                const picture = new Image();
                picture.src = source;
                await picture.decode();
                const scale = Math.min(4, 900 / Math.max(picture.naturalWidth || 300, picture.naturalHeight || 300));
                const w = Math.max(1, Math.round((picture.naturalWidth || 300) * scale)), h = Math.max(1, Math.round((picture.naturalHeight || 300) * scale)), turned = (element.turn || 0) % 180 !== 0;
                const canvas = document.createElement("canvas"), context = canvas.getContext("2d");
                canvas.width = turned ? h : w;
                canvas.height = turned ? w : h;
                context.fillStyle = "#fff";
                context.fillRect(0, 0, canvas.width, canvas.height);
                context.translate(canvas.width / 2, canvas.height / 2);
                context.rotate((element.turn || 0) * Math.PI / 180);
                context.drawImage(picture, -w / 2, -h / 2, w, h);
                if (element.mono) {
                    const pixels = context.getImageData(0, 0, canvas.width, canvas.height), data = pixels.data;
                    for (let i = 0; i < data.length; i += 4) data[i] = data[i + 1] = data[i + 2] = data[i] * .299 + data[i + 1] * .587 + data[i + 2] * .114 < 150 ? 0 : 255;
                    context.putImageData(pixels, 0, 0);
                }
                images.set(key, {url: canvas.toDataURL("image/png"), ratio: canvas.width / canvas.height});
            } catch (error) { images.set(key, null); }
        }
    }

    /* ---- Drawing ---- */

    const COLOURS = {black: "#000000", white: "#ffffff"};
    const colour = (name, values) => name === "length" ? values.colour || null : COLOURS[name] || null;

    /**
     * One label as a list of things to draw, with [left, top] being where it is on the page (codes line up with the
     * printer's dots there). Also what the designer tells about each element
     */
    function draw(design, values, left, top) {
        const dot = 25.4 / (design.dpi || 203), ops = [], notes = [];
        design.elements.forEach(function (element, index) {
            const turn = element.turn || 0, lying = turn % 180 !== 0, w = lying ? element.h : element.w, h = lying ? element.w : element.h;
            const note = notes[index] = {};
            // From the element's own upright space onto the label
            const place = (u, v, wide, tall) => turn === 90 ? [element.x + element.w - v - tall, element.y + u, tall, wide] : turn === 180 ? [element.x + element.w - u - wide, element.y + element.h - v - tall, wide, tall]
                : turn === 270 ? [element.x + v, element.y + element.h - u - wide, tall, wide] : [element.x + u, element.y + v, wide, tall];
            const point = (u, v) => place(u, v, 0, 0).slice(0, 2);
            if (element.kind === "box") {
                const fill = colour(element.fill, values), several = element.fill === "length" && (values.colours || []).length > 1 ? values.colours : null;
                if (several) {
                    // A band for each colour along the box, apart so that two of the same can be told
                    const along = Math.max(w, h), gap = Math.min(.8, along / several.length * .15), band = (along - gap * (several.length - 1)) / several.length;
                    several.forEach((one, i) => { const at = i * (band + gap); ops.push({op: "rects", colour: one, rects: [w > h ? place(at, 0, band, h) : place(0, at, w, band)]}); });
                } else if (fill) ops.push({op: "rects", colour: fill, rects: [[element.x, element.y, element.w, element.h]]});
                const line = Math.min(element.border || 0, element.w / 2, element.h / 2);
                if (line > 0) ops.push({op: "rects", colour: "#000000", rects: [[element.x, element.y, element.w, line], [element.x, element.y + element.h - line, element.w, line],
                    [element.x, element.y + line, line, element.h - 2 * line], [element.x + element.w - line, element.y + line, line, element.h - 2 * line]].filter(rect => rect[2] > 0 && rect[3] > 0)});
            } else if (element.kind === "text") {
                const text = fill(element.text, values), plate = element.colour === "length" && (values.colours || []).length > 1, ink = plate ? "#000000" : element.colour === "length" ? (values.colour ? values.ink : "#000000") : colour(element.colour, values) || "#000000";
                if (text === "") return;
                const set = fit(text, element.size, element.bold, w, h), em = set.size * POINT;
                note.size = set.smaller ? set.size : null;
                note.cut = !!set.cut;
                const first = h / 2 - ((set.lines.length - 1) * LINE + CAP) * em / 2 + CAP * em;
                set.lines.forEach(function (line, i) {
                    if (line === "") return;
                    // Placed by its left end, so the screen and the PDF agree
                    const long = widthOf(line, set.size, element.bold), u = element.align === "left" ? 0 : element.align === "right" ? w - long : (w - long) / 2;
                    // Over several colours neither black nor white can be read, so the text gets a white ground
                    if (plate) ops.push({op: "rects", colour: "#ffffff", rects: [place(Math.max(0, u - em * .25), first + i * LINE * em - (CAP + .2) * em, Math.min(w, long + em * .5), (CAP + .4) * em)]});
                    ops.push({op: "text", at: point(u, first + i * LINE * em), turn: turn, text: line, size: set.size, bold: !!element.bold, colour: ink});
                });
            } else if (element.kind === "image") {
                const image = images.get(imageKey(element));
                if (!image) { note.empty = true; return; }
                const wide = Math.min(element.w, element.h * image.ratio), tall = wide / image.ratio;
                ops.push({op: "image", rect: [element.x + (element.w - wide) / 2, element.y + (element.h - tall) / 2, wide, tall], url: image.url});
            } else if (element.kind === "code") {
                try {
                    const content = element.content || "{Code}", text = content === "{Code}" ? String((values.codes || {})[element.format] ?? values.Code ?? "") : fill(content, values);
                    const written = element.format === "CODE_39" ? text.toUpperCase() : text; // Code 39 has capitals only
                    const code = pattern(element.format, written);
                    // Positions snap to the printer's dots; [dx, dy] is what that moves
                    const snapped = rect => { const x = Math.round((rect[0] + left) / dot) * dot - left, y = Math.round((rect[1] + top) / dot) * dot - top; return [x, y, rect[2], rect[3]]; };
                    let module, wide, rects;
                    const total = Math.floor(w / dot + 1e-6);
                    if (code.bars && element.stretch && total >= code.count) {
                        const edges = spread(element.format + "|" + written, code, total);
                        wide = total * dot;
                        module = wide / code.count;
                        rects = code.bars.map((bar, i) => [edges[2 * i] * dot, 0, (edges[2 * i + 1] - edges[2 * i]) * dot, h]);
                    } else {
                        const dots = Math.floor((code.bars ? w / code.count : Math.min(w / code.count, h / code.rows)) / dot + 1e-6);
                        if (dots < 1) throw new Error("Too small for " + text);
                        module = dots * dot;
                        wide = module * code.count;
                        rects = code.bars ? code.bars.map(([start, width]) => [start * module, 0, width * module, h]) : code.cells.map(([x, y, width]) => [x * module, y * module, width * module, module]);
                    }
                    const tall = code.bars ? h : module * code.rows, u = (w - wide) / 2, v = (h - tall) / 2;
                    const whole = place(u, v, wide, tall), at = snapped(whole), dx = at[0] - whole[0], dy = at[1] - whole[1];
                    const onLabel = list => list.map(rect => { const put = place(u + rect[0], v + rect[1], rect[2], rect[3]); return [put[0] + dx, put[1] + dy, put[2], put[3]]; });
                    /* For paper: printers blacken every dot a shape touches, so a bar that ends exactly between two dots gets one
                       more. Each edge towards white is drawn a little inside its last dot; the dots printed are then the right ones */
                    const inner = () => {
                        const less = dot * .3;
                        if (code.bars) return onLabel(rects.map(([x, y, wide, tall]) => [x + less, y, wide - 2 * less, tall]));
                        const fine = [];
                        for (let y = 0; y < code.rows; y++) for (let x = 0; x < code.count; x++) {
                            if (!code.black(x, y)) continue;
                            const start = x, above = code.black(x, y - 1), below = code.black(x, y + 1);
                            while (code.black(x + 1, y) && code.black(x + 1, y - 1) === above && code.black(x + 1, y + 1) === below) x++;
                            const left = start * module + (code.black(start - 1, y) ? 0 : less), top = y * module + (above ? 0 : less);
                            fine.push([left, top, (x + 1) * module - (code.black(x + 1, y) ? 0 : less) - left, (y + 1) * module - (below ? 0 : less) - top]);
                        }
                        return onLabel(fine);
                    };
                    ops.push({op: "rects", colour: "#000000", rects: onLabel(rects), inner: inner});
                    note.module = module;
                    note.needs = code.count * dot;
                    // Bars that aren't whole dots wide differ too little below 1.3 dots
                    note.risky = module < (code.bars ? .16 : .2) || (code.bars && element.stretch && total > code.count && module < 1.3 * dot);
                } catch (error) {
                    note.error = error.message;
                    ops.push({op: "error", rect: [element.x, element.y, element.w, element.h]});
                }
            }
        });
        return {ops: ops, notes: notes};
    }

    function svgOf(ops) {
        const rects = list => list.map(r => "M" + round(r[0]) + " " + round(r[1]) + "h" + round(r[2]) + "v" + round(r[3]) + "h" + round(-r[2]) + "z").join("");
        return ops.map(op => {
            if (op.op === "rects") return "<path fill='" + escape(op.colour) + "' shape-rendering='crispEdges' d='" + rects(op.rects) + "'/>";
            if (op.op === "text") return "<text transform='translate(" + round(op.at[0]) + " " + round(op.at[1]) + ") rotate(" + op.turn + ")' font-family='" + FONT + "' font-weight='" + (op.bold ? 700 : 400) + "' font-size='" + round(op.size * POINT) + "' fill='" + escape(op.colour) + "' xml:space='preserve'>" + escape(op.text) + "</text>";
            if (op.op === "image") return "<image x='" + round(op.rect[0]) + "' y='" + round(op.rect[1]) + "' width='" + round(op.rect[2]) + "' height='" + round(op.rect[3]) + "' href='" + op.url + "'/>";
            const [x, y, w, h] = op.rect;
            return "<path d='M" + x + " " + y + "h" + w + "v" + h + "h" + -w + "zl" + w + " " + h + "M" + (x + w) + " " + y + "l" + -w + " " + h + "' fill='none' stroke='#dc3545' stroke-width='.25'/>";
        }).join("");
    }

    /* ---- Pages ---- */

    const places = design => design.grid.cols * design.grid.rows;
    const origin = (design, place) => [design.grid.left + (place % design.grid.cols) * (design.cell.w + design.grid.gapX), design.grid.top + Math.floor(place / design.grid.cols) * (design.cell.h + design.grid.gapY)];

    /** Which label goes where: [[{values, left, top}, ...] per page]. skip: places of the first page already used */
    function pages(design, list, skip) {
        const all = [], per = places(design);
        list.forEach((values, i) => {
            const place = i + (skip || 0), page = Math.floor(place / per);
            const [left, top] = origin(design, place % per);
            (all[page] = all[page] || []).push({values: values, left: left, top: top});
        });
        return all.filter(Boolean);
    }
    function pageSvg(design, labels) {
        return "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 " + design.page.w + " " + design.page.h + "'><rect width='" + design.page.w + "' height='" + design.page.h + "' fill='#fff'/>"
            // Where the labels are on a sheet; not printed
            + (places(design) < 2 ? "" : "<path fill='none' stroke='#ced4da' stroke-width='" + design.page.w / 700 + "' d='" + Array.from({length: places(design)}, (_, i) => origin(design, i)).map(([x, y]) => "M" + round(x) + " " + round(y) + "h" + round(design.cell.w) + "v" + round(design.cell.h) + "h" + round(-design.cell.w) + "z").join("") + "'/>")
            + labels.map(label =>
            "<g transform='translate(" + round(label.left) + " " + round(label.top) + ")'>" + svgOf(draw(design, label.values, label.left, label.top).ops) + "</g>").join("") + "</svg>";
    }

    /** What can't be printed, as [{values, error}] */
    function problems(design, list) {
        const found = [];
        list.forEach(values => { const wrong = draw(design, values, 0, 0).notes.find(note => note && note.error); if (wrong) found.push({values: values, error: wrong.error}); });
        return found;
    }

    /** Those with a code so fine that it may not scan */
    const risky = (design, list) => list.filter(values => draw(design, values, 0, 0).notes.some(note => note && note.risky));

    /** The PDF: vector codes, a page as large as the paper, and the wish to be printed at 100% */
    async function pdf(design, list, skip) {
        await script("jspdf/jspdf.v4.2.1.min.js");
        const {w, h} = design.page, shape = {format: [w, h], orientation: w > h ? "landscape" : "portrait"};
        const doc = new window.jspdf.jsPDF({unit: "mm", format: shape.format, orientation: shape.orientation, compress: true, putOnlyUsedFonts: true});
        for (const bold of [false, true]) {
            const bytes = new Uint8Array(await font(bold)), name = bold ? "bold.ttf" : "normal.ttf";
            let text = "";
            for (let i = 0; i < bytes.length; i += 8192) text += String.fromCharCode.apply(null, bytes.subarray(i, i + 8192));
            doc.addFileToVFS(name, btoa(text));
            doc.addFont(name, FONT, bold ? "bold" : "normal");
        }
        doc.viewerPreferences({PrintScaling: "None", PickTrayByPDFSize: true});
        const unit = 72 / 25.4, number = value => value.toFixed(4);
        pages(design, list, skip).forEach(function (labels, i) {
            if (i) doc.addPage(shape.format, shape.orientation);
            labels.forEach(function (label) {
                draw(design, label.values, label.left, label.top).ops.forEach(function (op) {
                    if (op.op === "rects") {
                        // One path for all of a code, so no viewer shows seams between its modules
                        doc.setFillColor(op.colour);
                        doc.internal.write((op.inner ? op.inner() : op.rects).map(r => [(label.left + r[0]) * unit, (h - label.top - r[1] - r[3]) * unit, r[2] * unit, r[3] * unit].map(number).join(" ") + " re").join("\n") + "\nf");
                    } else if (op.op === "text") {
                        doc.setFont(FONT, op.bold ? "bold" : "normal");
                        doc.setFontSize(op.size);
                        doc.setTextColor(op.colour);
                        doc.text(op.text, label.left + op.at[0], label.top + op.at[1], {angle: -op.turn, baseline: "alphabetic"});
                    } else if (op.op === "image") doc.addImage(op.url, "PNG", label.left + op.rect[0], label.top + op.rect[1], op.rect[2], op.rect[3], op.url.length + op.url.slice(-40), "FAST");
                });
            });
        });
        return doc;
    }

    /** The code types whose value is the asset's own code */
    const codeTypes = design => [...new Set(design.elements.filter(element => element.kind === "code" && (element.content || "{Code}") === "{Code}").map(element => element.format))];

    return {FORMATS, FIELDS, load, prepareImages, draw, svgOf, pages, pageSvg, places, origin, problems, risky, pdf, codeTypes, escape, pattern};
})();
