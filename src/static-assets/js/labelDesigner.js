/* The label designer (maintenance/labelDesigner): elements dragged on a label, with their millimetres beside it. labels.js draws */
$(function () {
    const $page = $("#labelDesigner");
    if (!$page.length) return;
    const info = JSON.parse(document.getElementById("labelData").textContent), root = $page.data("root");
    const canvas = document.getElementById("labelCanvas"), $side = $("#labelInspector");
    const NAMES = {code: "Code", text: "Text", image: "Image", box: "Box"}, GRID = .5, SVG = "http://www.w3.org/2000/svg";
    const toast = Swal.mixin({toast: true, position: "top-end", showConfirmButton: false, timer: 3500});
    const copy = value => JSON.parse(JSON.stringify(value));
    const near = value => Math.round(value * 100) / 100;

    let design = info.template.design, selected = null, scale = 10, notes = [];
    let saved = JSON.stringify(design), savedName = $("#labelName").val();

    /* ---- Changes, and taking them back ---- */

    const past = [], future = [];
    let last = JSON.stringify(design), lastKey = null, lastAt = 0;
    /** After a change. Changes with the same key in quick succession (typing, arrow keys) are taken back together */
    function changed(key) {
        const now = JSON.stringify(design);
        if (now !== last) {
            if (!key || key !== lastKey || Date.now() - lastAt > 1000) past.push(last);
            if (past.length > 200) past.shift();
            future.length = 0;
            last = now;
            lastKey = key || null;
            lastAt = Date.now();
        }
        redraw();
    }
    function step(from, to) {
        if (!from.length) return;
        to.push(last);
        last = from.pop();
        lastKey = null;
        design = JSON.parse(last);
        if (selected !== null && !design.elements[selected]) selected = null;
        redraw();
        inspect();
    }
    $("#labelUndo").on("click", () => step(past, future));
    $("#labelRedo").on("click", () => step(future, past));
    const unsaved = () => last !== saved || $("#labelName").val() !== savedName;
    let saving = false, savedAt = null;
    function buttons() {
        const open = unsaved();
        $("#labelUndo").prop("disabled", !past.length);
        $("#labelRedo").prop("disabled", !future.length);
        $("#labelSave").prop("disabled", saving || !open).html(saving ? "<i class='fas fa-spinner fa-spin mr-1'></i>Saving" : "Save");
        $("#labelState").attr("data-state", saving ? "saving" : open ? "open" : savedAt ? "saved" : "")
            .html(saving ? "" : open ? "<i class='fas fa-circle mr-1'></i>Not saved" : savedAt ? "<i class='fas fa-check mr-1'></i>Saved " + savedAt : "");
    }
    $("#labelName").on("input", buttons);
    $(window).on("beforeunload", () => unsaved() ? "Not saved yet" : undefined);

    function save(done) {
        if (saving) return;
        saving = true;
        buttons();
        const name = $("#labelName").val(), sent = JSON.stringify(design);
        $.ajax({url: root + "/api/labels/save.php", type: "POST", dataType: "json", data: {labelTemplates_id: info.template.id, name: name, design: sent}}).done(function (answer) {
            if (!answer.result) return void bootbox.alert({title: "Not saved", message: (answer.error && answer.error.message) || "The template could not be saved"});
            [saved, savedName] = [sent, name];
            savedAt = new Date().toLocaleTimeString("en-GB", {hour: "2-digit", minute: "2-digit"});
            if (done) done();
        }).fail(() => bootbox.alert({title: "Not saved", message: "No connection to the server"})).always(() => { saving = false; buttons(); });
    }
    $("#labelSave").on("click", () => save(() => bootbox.dialog({title: "<i class='fas fa-check-circle text-success mr-2'></i>Template saved", message: escape(savedName), onEscape: true, backdrop: true, className: "labelSaved", buttons: {
        edit: {label: "Keep editing", className: "btn-default"}, print: {label: "Print labels", className: "btn-primary", callback: () => { location.href = $("#labelBack")[0].href; }}
    }})));
    $("#labelBack").on("click", function (event) {
        if (!unsaved()) return;
        event.preventDefault();
        save(() => { location.href = this.href; });
    });

    /* ---- The label ---- */

    const make = (name, attributes, parent) => { const element = document.createElementNS(SVG, name); Object.entries(attributes).forEach(([key, value]) => element.setAttribute(key, value)); if (parent) parent.appendChild(element); return element; };
    let guides = [];

    function redraw() {
        Labels.prepareImages(design, info.logo).then(draw);
        draw();
        buttons();
    }
    function draw() {
        const {w, h} = design.cell, room = canvas.clientWidth - 32;
        if (room < 50) return;
        scale = Math.min(room / w, Math.max(320, window.innerHeight * .62) / h, 24);
        const pad = 6 / scale, unit = 1 / scale;
        const drawn = Labels.draw(design, info.sample, design.grid.left, design.grid.top);
        notes = drawn.notes;
        const svg = make("svg", {viewBox: [-pad, -pad, w + 2 * pad, h + 2 * pad].join(" "), width: (w + 2 * pad) * scale, height: (h + 2 * pad) * scale});
        make("rect", {x: 0, y: 0, width: w, height: h, rx: Labels.places(design) > 1 ? 0 : 1.2, class: "labelPaperEdge", "stroke-width": unit}, svg);
        const lines = make("g", {class: "labelLines", "stroke-width": unit * .5}, svg);
        for (let x = 5; x < w; x += 5) make("path", {d: "M" + x + " 0V" + h}, lines);
        for (let y = 5; y < h; y += 5) make("path", {d: "M0 " + y + "H" + w}, lines);
        const content = make("g", {}, svg);
        content.innerHTML = Labels.svgOf(drawn.ops);
        design.elements.forEach((element, i) => {
            const hit = make("rect", {x: element.x, y: element.y, width: element.w, height: element.h, class: "labelHit" + (i === selected ? " is-selected" : ""), "stroke-width": unit * (i === selected ? 1.5 : 1), "data-element": i}, svg);
            make("title", {}, hit).textContent = NAMES[element.kind];
        });
        guides.forEach(guide => make("path", {d: guide.x !== undefined ? "M" + guide.x + " " + -pad + "V" + (h + pad) : "M" + -pad + " " + guide.y + "H" + (w + pad), class: "labelGuide", "stroke-width": unit}, svg));
        const one = design.elements[selected];
        if (one) for (const [sx, sy] of [[0, 0], [.5, 0], [1, 0], [0, .5], [1, .5], [0, 1], [.5, 1], [1, 1]]) {
            const size = 9 * unit;
            make("rect", {x: one.x + one.w * sx - size / 2, y: one.y + one.h * sy - size / 2, width: size, height: size, class: "labelHandle", "stroke-width": unit, "data-sx": sx, "data-sy": sy, style: "cursor:" + (sx === .5 ? "ns" : sy === .5 ? "ew" : sx === sy ? "nwse" : "nesw") + "-resize"}, svg);
        }
        canvas.replaceChildren(svg);
        const several = Labels.places(design) > 1;
        $("#labelSheet").toggleClass("d-none", !several);
        if (several) $("#labelSheet").html(Labels.pageSvg(design, Labels.pages(design, Array(Labels.places(design)).fill(info.sample), 0)[0]));
        showNotes();
    }

    /* ---- Dragging and resizing. Edges and middles catch on the label's and the other elements'; Alt turns that off ---- */

    let drag = null;
    canvas.addEventListener("pointerdown", function (event) {
        if (event.button) return;
        const handle = event.target.closest(".labelHandle"), hit = event.target.closest(".labelHit");
        canvas.focus({preventScroll: true});
        if (!handle) {
            const index = hit ? Number(hit.dataset.element) : null;
            if (index !== selected) { selected = index; draw(); inspect(); }
            if (index === null) return;
        }
        event.preventDefault();
        drag = {x: event.clientX, y: event.clientY, from: copy(design.elements[selected]), handle: handle ? [Number(handle.dataset.sx), Number(handle.dataset.sy)] : null, moved: false};
        canvas.setPointerCapture(event.pointerId);
    });
    function catches(axis) {
        const long = axis === "x" ? "w" : "h", lines = [0, design.cell[long] / 2, design.cell[long]];
        design.elements.forEach((one, i) => { if (i !== selected) lines.push(one[axis], one[axis] + one[long] / 2, one[axis] + one[long]); });
        return lines;
    }
    /** Moves a value onto the nearest line one of `edges` (offsets from it) comes close to, otherwise onto the grid */
    function snap(value, edges, axis, free) {
        if (free) return near(value);
        let best = null;
        for (const line of catches(axis)) for (const edge of edges) {
            const away = Math.abs(value + edge - line);
            if (away < 5 / scale && (!best || away < best.away)) best = {away: away, value: line - edge, line: line};
        }
        if (!best) return near(Math.round(value / GRID) * GRID);
        guides.push({[axis]: best.line});
        return near(best.value);
    }
    canvas.addEventListener("pointermove", function (event) {
        if (!drag) return;
        const dx = (event.clientX - drag.x) / scale, dy = (event.clientY - drag.y) / scale, one = design.elements[selected], from = drag.from, free = event.altKey;
        if (!drag.moved && Math.hypot(dx, dy) * scale < 4) return;
        drag.moved = true;
        guides = [];
        if (!drag.handle) {
            one.x = snap(from.x + dx, [0, from.w / 2, from.w], "x", free);
            one.y = snap(from.y + dy, [0, from.h / 2, from.h], "y", free);
        } else {
            const [sx, sy] = drag.handle;
            const side = (axis, long, s, by) => {
                if (s === .5) return;
                const other = s ? from[axis] : from[axis] + from[long], edge = snap((s ? from[axis] + from[long] : from[axis]) + by, [0], axis, free);
                one[long] = near(Math.max(1, s ? edge - other : other - edge));
                one[axis] = s ? from[axis] : near(other - one[long]);
            };
            side("x", "w", sx, dx);
            side("y", "h", sy, dy);
        }
        draw();
        numbers();
    });
    const drop = function () {
        if (!drag) return;
        const moved = drag.moved;
        drag = null;
        guides = [];
        if (moved) changed(); else draw();
    };
    canvas.addEventListener("pointerup", drop);
    canvas.addEventListener("pointercancel", drop);

    /* ---- Keyboard ---- */

    document.addEventListener("keydown", function (event) {
        const typing = $(event.target).is("input, textarea, select") || $(".modal.show").length, command = event.ctrlKey || event.metaKey, key = event.key.toLowerCase();
        if (command && key === "s") { event.preventDefault(); if (unsaved()) save(); return; }
        if (typing) return;
        if (command && key === "z") { event.preventDefault(); return event.shiftKey ? step(future, past) : step(past, future); }
        if (command && key === "y") { event.preventDefault(); return step(future, past); }
        const one = design.elements[selected];
        if (!one) return;
        if (command && key === "d") { event.preventDefault(); return duplicate(); }
        if (key === "delete" || key === "backspace") { event.preventDefault(); return remove(); }
        if (key === "escape") { selected = null; draw(); return inspect(); }
        const by = event.shiftKey ? 5 : event.altKey ? .1 : GRID, move = {arrowleft: [-by, 0], arrowright: [by, 0], arrowup: [0, -by], arrowdown: [0, by]}[key];
        if (!move) return;
        event.preventDefault();
        one.x = near(one.x + move[0]);
        one.y = near(one.y + move[1]);
        changed("move" + selected);
        numbers();
    });

    /* ---- Adding, turning, removing ---- */

    function add(element) {
        design.elements.push(Object.assign({turn: 0}, element));
        selected = design.elements.length - 1;
        changed();
        inspect();
    }
    $page.on("click", "[data-add]", function () {
        const {w, h} = design.cell, kind = $(this).data("add"), side = near(Math.min(w, h) * .4), middle = (wide, tall) => ({x: near((w - wide) / 2), y: near((h - tall) / 2), w: near(wide), h: near(tall)});
        if (kind === "code") add({kind: "code", ...middle(side, side), format: "QR_CODE", content: "{Code}", stretch: false});
        else if (kind === "text") add({kind: "text", ...middle(w * .6, Math.min(5, h * .3)), text: "{Asset ID}", size: 8, bold: false, align: "center", colour: "black"});
        else if (kind === "image") add({kind: "image", ...middle(side, side), source: "logo", mono: true});
        else add({kind: "box", ...middle(w * .5, h * .4), fill: "none", border: .3});
    });
    function remove() { design.elements.splice(selected, 1); selected = null; changed(); inspect(); }
    function duplicate() { const one = copy(design.elements[selected]); one.x = near(one.x + 1); one.y = near(one.y + 1); add(one); }
    /** Puts an element's box the other way round about its middle */
    function turnBox(one, turn) {
        if ((turn - one.turn) % 180) { const [cx, cy] = [one.x + one.w / 2, one.y + one.h / 2]; [one.w, one.h] = [one.h, one.w]; one.x = near(cx - one.w / 2); one.y = near(cy - one.h / 2); }
        one.turn = turn;
    }
    /** The whole label a quarter turn clockwise, contents included */
    function turnLabel() {
        const {w, h} = design.cell, page = design.page;
        design.elements.forEach(one => { Object.assign(one, {x: near(h - one.y - one.h), y: one.x, w: one.h, h: one.w, turn: (one.turn + 90) % 360}); });
        design.cell = {w: h, h: w};
        design.page = {w: page.h, h: page.w};
        const grid = design.grid;
        design.grid = {cols: grid.rows, rows: grid.cols, left: grid.top, top: grid.left, gapX: grid.gapY, gapY: grid.gapX};
        changed();
        inspect();
    }

    /* ---- The fields beside the label ---- */

    const escape = Labels.escape;
    const field = (label, input, cls) => "<div class='form-group col " + (cls || "") + "'><label>" + label + "</label>" + input + "</div>";
    const numeric = (key, value, more) => "<input type='number' class='form-control form-control-sm' data-key='" + key + "' value='" + value + "' step='0.1' " + (more || "") + ">";
    const select = (key, value, options) => "<select class='form-control form-control-sm' data-key='" + key + "'>" + options.map(([v, name]) => "<option value='" + v + "'" + (String(v) === String(value) ? " selected" : "") + ">" + escape(name) + "</option>").join("") + "</select>";
    const check = (key, on, name) => "<div class='custom-control custom-checkbox mb-2'><input type='checkbox' class='custom-control-input' id='label-" + key + "' data-key='" + key + "'" + (on ? " checked" : "") + "><label class='custom-control-label font-weight-normal' for='label-" + key + "'>" + name + "</label></div>";
    const fieldButtons = names => "<div class='labelFields' role='group' aria-label='Insert a field'>" + names.map(name => "<button type='button' class='btn btn-xs btn-default' data-field='" + escape(name) + "'>" + escape(name) + "</button>").join("") + "</div>";

    function inspect() {
        const one = design.elements[selected], row = html => "<div class='form-row'>" + html + "</div>";
        let html;
        if (!one) {
            const grid = design.grid, several = Labels.places(design) > 1;
            html = "<h6 class='font-weight-bold'>Size</h6>"
                + row(field(several ? "Page width" : "Width in mm", numeric("page.w", design.page.w)) + field(several ? "Page height" : "Height in mm", numeric("page.h", design.page.h)))
                + row(field("Printer", select("dpi", design.dpi, info.dpi.map(dpi => [dpi, dpi + " dpi"]))) + "<div class='form-group col d-flex align-items-end'><button type='button' class='btn btn-sm btn-default btn-block' id='labelTurn'><i class='fas fa-redo mr-1'></i>Turn label</button></div>")
                + "<h6 class='font-weight-bold mt-2'>Grid</h6>"
                + row(field("Columns", numeric("grid.cols", grid.cols, "min='1' max='50' step='1'")) + field("Rows", numeric("grid.rows", grid.rows, "min='1' max='50' step='1'")))
                + (several ? row(field("Label width", numeric("cell.w", near(design.cell.w))) + field("Label height", numeric("cell.h", near(design.cell.h))))
                    + row(field("Margin X", numeric("grid.left", grid.left)) + field("Margin Y", numeric("grid.top", grid.top)))
                    + row(field("Gap X", numeric("grid.gapX", grid.gapX)) + field("Gap Y", numeric("grid.gapY", grid.gapY)))
                    + "<button type='button' class='btn btn-sm btn-default btn-block' id='labelFill'>Fill the page</button>" : "")
                + (design.elements.length ? "<h6 class='font-weight-bold mt-3'>Layers</h6><div class='list-group list-group-flush labelElements'>" + design.elements.map((element, i) => "<button type='button' class='list-group-item list-group-item-action' data-select='" + i + "'><i class='fa-fw mr-1 " + {code: "fas fa-qrcode", text: "fas fa-font", image: "far fa-image", box: "far fa-square"}[element.kind] + "'></i>"
                    + escape(element.kind === "text" ? element.text : element.kind === "code" ? Labels.FORMATS[element.format].name : NAMES[element.kind]) + "</button>").reverse().join("") + "</div>" : "");
        } else {
            html = "<div class='d-flex align-items-center mb-2'><h6 class='font-weight-bold mb-0 mr-auto'>" + NAMES[one.kind] + "</h6>"
                + [["labelBackward", "fa-arrow-down", "To the back"], ["labelForward", "fa-arrow-up", "To the front"], ["labelCopy", "fa-copy", "Duplicate (Ctrl+D)"], ["labelRemove", "fa-trash text-danger", "Remove (Del)"]].map(([id, icon, name]) => "<button type='button' class='btn btn-sm btn-tool' id='" + id + "' title='" + name + "' aria-label='" + name + "'><i class='fas " + icon + "'></i></button>").join("") + "</div>";
            if (one.kind === "code") html += row(field("Type", select("format", one.format, Object.entries(Labels.FORMATS).map(([key, type]) => [key, type.name]))))
                + row(field("Content", select("own", one.content === "{Code}" ? 0 : 1, [[0, "Asset's code"], [1, "Own text"]])))
                + (one.content === "{Code}" ? "" : row(field("Text", "<input class='form-control form-control-sm' data-key='content' maxlength='500' value='" + escape(one.content) + "'>")) + fieldButtons(["Code"].concat(Labels.FIELDS)))
                + (Labels.FORMATS[one.format].square ? "" : check("stretch", one.stretch, "Use the full width"));
            else if (one.kind === "text") html += row(field("Text", "<textarea class='form-control form-control-sm' data-key='text' rows='2' maxlength='500'>" + escape(one.text) + "</textarea>")) + fieldButtons(Labels.FIELDS)
                + row(field("Size in pt", numeric("size", one.size, "min='3' max='300' step='0.5'")) + field("Align", select("align", one.align, [["left", "Left"], ["center", "Centre"], ["right", "Right"]])) + field("Colour", select("colour", one.colour, [["black", "Black"], ["white", "White"], ["length", "Cable length"]])))
                + check("bold", one.bold, "Bold");
            else if (one.kind === "image") html += row(field("Image", select("logo", one.source === "logo" ? 1 : 0, [[1, "Business logo"]].concat(info.canUpload || one.source !== "logo" ? [[0, "Own image"]] : [])))) + "<input type='file' class='d-none' id='labelFile' accept='image/png,image/jpeg'>"
                + (one.source === "logo" || !info.canUpload ? "" : "<button type='button' class='btn btn-sm btn-default mb-2' id='labelUpload'>Choose image…</button>") + check("mono", one.mono, "Black and white");
            else html += row(field("Fill", select("fill", one.fill, [["none", "None"], ["black", "Black"], ["white", "White"], ["length", "Cable length"]])) + field("Line in mm", numeric("border", one.border, "min='0' max='50'")));
            html += "<div class='labelNote small' role='status'></div>" + row(field("X", numeric("x", one.x)) + field("Y", numeric("y", one.y)) + field("Turned", select("turn", one.turn, [[0, "0°"], [90, "90°"], [180, "180°"], [270, "270°"]])))
                + row(field("Width", numeric("w", one.w, "min='0.1'")) + field("Height", numeric("h", one.h, "min='0.1'")) + field("Centre", "<div class='btn-group btn-group-sm d-flex'><button type='button' class='btn btn-default' data-centre='x' title='Centre across' aria-label='Centre across'><i class='fas fa-arrows-alt-h'></i></button><button type='button' class='btn btn-default' data-centre='y' title='Centre down' aria-label='Centre down'><i class='fas fa-arrows-alt-v'></i></button></div>"));
        }
        $side.html(html);
        // The labels name their fields
        $side.find(".form-group").each(function (i) { const $input = $(this).find("[data-key]"); if ($input.length) { $input.attr("id", "labelField" + i); $(this).find("label").attr("for", "labelField" + i); } });
        showNotes();
    }
    /** What the element's look says: module size, text made smaller, nothing to show */
    function showNotes() {
        const one = design.elements[selected], note = notes[selected] || {}, $note = $side.find(".labelNote").removeClass("text-danger text-muted");
        if (!one || !$note.length) return;
        let text = "", bad = false;
        if (one.kind === "code") {
            if (note.error) { text = note.error; bad = true; }
            else if (note.module) {
                const square = Labels.FORMATS[one.format].square;
                bad = note.risky;
                text = (square ? "Dots " : "Bars from ") + note.module.toFixed(2) + " mm" + (bad ? ": may not scan" : "");
            }
        } else if (note.size) { text = note.cut ? "Too long: cut off" : "Shown at " + note.size + " pt to fit"; bad = note.cut; }
        else if (note.empty) text = one.source === "logo" ? "The business has no logo" : "No image yet";
        $note.text(text).addClass(bad ? "text-danger" : "text-muted");
    }
    function numbers() {
        const one = design.elements[selected];
        if (one) ["x", "y", "w", "h"].forEach(key => $side.find("[data-key='" + key + "']").val(one[key]));
    }

    $side.on("input change", "[data-key]", function (event) {
        const key = $(this).data("key"), one = design.elements[selected], isNumber = this.type === "number", value = this.type === "checkbox" ? this.checked : isNumber ? parseFloat(String(this.value).replace(",", ".")) : this.value;
        if (event.type === "input" && (this.tagName === "SELECT" || this.type === "checkbox")) return; // They change once
        if (isNumber && (!isFinite(value) || (this.min !== "" && value < Number(this.min)) || (this.max !== "" && value > Number(this.max)))) return void $(this).toggleClass("is-invalid", true);
        $(this).removeClass("is-invalid");
        if (!one) {
            if (key === "dpi") design.dpi = Number(value);
            else {
                const [part, name] = key.split("."), before = Labels.places(design), grid = design.grid;
                if ((part === "page" || part === "cell") && (value < 2 || value > 1000)) return void $(this).addClass("is-invalid");
                design[part][name] = name === "cols" || name === "rows" ? Math.round(value) : near(value);
                if (Labels.places(design) === 1 && (part === "page" || name === "cols" || name === "rows")) {
                    Object.assign(grid, {left: 0, top: 0, gapX: 0, gapY: 0});
                    design.cell = {w: design.page.w, h: design.page.h};
                } else if (name === "cols" || name === "rows") fillPage();
                if ((before > 1) !== (Labels.places(design) > 1)) { changed(key); inspect(); return void $side.find("[data-key='" + key + "']").trigger("focus"); }
                ["w", "h"].forEach(side => $side.find("[data-key='cell." + side + "']").not(this).val(near(design.cell[side])));
            }
            return changed(key);
        }
        if (key === "own") { one.content = Number(value) ? "{Asset ID}" : "{Code}"; changed(); return inspect(); }
        if (key === "logo") { if (Number(value)) { one.source = "logo"; changed(); return inspect(); } return $("#labelFile").trigger("click"); }
        if (key === "turn") { turnBox(one, Number(value)); changed(); return numbers(); }
        if (key === "content" && value === "") return;
        one[key] = isNumber ? near(value) : value;
        if (key === "format" && Labels.FORMATS[value].square) one.stretch = false;
        changed(key + selected);
        if (key === "format") inspect();
    });
    /** Labels as big as the page's columns and rows allow, with the same margin on both sides */
    function fillPage() {
        const {page, grid} = design, long = (whole, margin, count, gap) => Math.max(2, Math.floor((whole - 2 * margin - (count - 1) * gap) / count * 1000) / 1000);
        design.cell = {w: long(page.w, grid.left, grid.cols, grid.gapX), h: long(page.h, grid.top, grid.rows, grid.gapY)};
    }
    $side.on("click", "#labelFill", () => { fillPage(); changed(); inspect(); });
    $side.on("click", "#labelTurn", turnLabel);
    $side.on("click", "[data-select]", function () { selected = Number($(this).data("select")); draw(); inspect(); });
    $side.on("click", "#labelRemove", remove);
    $side.on("click", "#labelCopy", duplicate);
    const reorder = to => { const [one] = design.elements.splice(selected, 1); selected = to < 0 ? 0 : Math.min(to, design.elements.length); design.elements.splice(selected, 0, one); changed(); };
    $side.on("click", "#labelForward", () => reorder(selected + 1));
    $side.on("click", "#labelBackward", () => reorder(selected - 1));
    $side.on("click", "[data-centre]", function () {
        const one = design.elements[selected], axis = $(this).data("centre"), long = axis === "x" ? "w" : "h";
        one[axis] = near((design.cell[long] - one[long]) / 2);
        changed();
        numbers();
    });
    $side.on("click", "[data-field]", function () {
        const input = $side.find("textarea[data-key=text], input[data-key=content]")[0], text = "{" + $(this).data("field") + "}";
        input.setRangeText(text, input.selectionStart, input.selectionEnd, "end");
        input.focus();
        $(input).trigger("input");
    });
    $side.on("click", "#labelUpload", () => $("#labelFile").trigger("click"));
    $side.on("cancel", "#labelFile", inspect);
    $side.on("change", "#labelFile", async function () {
        const file = this.files[0], one = design.elements[selected];
        if (!file) return inspect();
        try {
            const picture = await createImageBitmap(file), size = Math.min(1, 600 / Math.max(picture.width, picture.height)), shrunk = document.createElement("canvas");
            shrunk.width = Math.max(1, Math.round(picture.width * size));
            shrunk.height = Math.max(1, Math.round(picture.height * size));
            const context = shrunk.getContext("2d");
            context.fillStyle = "#fff";
            context.fillRect(0, 0, shrunk.width, shrunk.height);
            context.drawImage(picture, 0, 0, shrunk.width, shrunk.height);
            let data = shrunk.toDataURL("image/png");
            if (data.length > 390000) data = shrunk.toDataURL("image/jpeg", .85);
            if (data.length > 390000) throw new Error();
            one.source = data;
            changed();
        } catch (error) { toast.fire({type: "error", title: "This image can't be used"}); }
        inspect();
    });

    Labels.load($page.data("assets")).then(function () {
        redraw();
        inspect();
        let width = 0;
        new ResizeObserver(() => { if (canvas.clientWidth !== width) { width = canvas.clientWidth; draw(); } }).observe(canvas);
        $page.attr("data-ready", "1");
    }).catch(error => bootbox.alert(escape(error.message)));
});
