/* The labels page (maintenance/barcodeGenerator): a template, some assets, a PDF. labels.js draws */
$(function () {
    const $page = $("#labelPrint");
    if (!$page.length) return;
    const info = JSON.parse(document.getElementById("labelData").textContent), root = $page.data("root");
    const storeKey = "adamrms.label";
    const SAMPLE = {Code: "LX-004", codes: {EAN_13: "2000000000046", EAN_8: "20000042", UPC_A: "400000000046"}, "Asset ID": "LX-004", "Asset type": "Moving head spot", Manufacturer: "Example", Category: "Moving lights", "Storage location": "Shelf 3",
        "Storage path": "Warehouse › Shelf 3", Weight: "12.5 kg", Length: "5 m", Business: "", "Field 1": "5", colour: "#ffc107", ink: "#000000"};
    const plain = html => $("<div>").html(html || "").text();
    const toast = Swal.mixin({toast: true, position: "top-end", showConfirmButton: false, timer: 4000});
    const post = (endpoint, data) => Promise.resolve($.ajax({url: root + "/api/labels/" + endpoint + ".php", type: "POST", data: data, dataType: "json"})).then(answer => {
        if (!answer.result) throw new Error(plain(answer.error && answer.error.message) || "Not possible");
        return answer.response;
    }, () => { throw new Error("No connection to the server"); });
    const failed = error => bootbox.alert($("<div>").text(error.message).html());

    let template = null, labels = [], shown = 0, asked = 0;
    const number = (selector, least, most) => Math.min(most, Math.max(least, parseInt($(selector).val(), 10) || least));
    const assets = () => $("#assetSearch").val() || [];
    const repeated = list => { const copies = number("#labelCopies", 1, 100); return copies === 1 ? list : list.flatMap(values => Array(copies).fill(values)); };
    const skip = () => template ? number("#labelStart", 1, Labels.places(template.design)) - 1 : 0;
    const size = design => design.page.w + " × " + design.page.h + " mm" + (Labels.places(design) > 1 ? ", " + design.grid.cols + " × " + design.grid.rows : "");

    /* ---- Templates ---- */

    function listTemplates() {
        const $list = $("#labelTemplates").empty();
        info.templates.forEach(function (one) {
            const chosen = template === one;
            const $card = $("<div class='labelTemplate'>").toggleClass("is-chosen", chosen).appendTo($list);
            const $pick = $("<button type='button' role='radio'>").attr("aria-checked", chosen ? "true" : "false").on("click", () => choose(one)).appendTo($card);
            const full = Array(Labels.places(one.design)).fill(SAMPLE);
            $("<span class='labelThumb'>").html(Labels.pageSvg(one.design, Labels.pages(one.design, full, 0)[0])).appendTo($pick);
            $("<b>").text(one.name).appendTo($pick);
            $("<small>").text(size(one.design)).appendTo($pick);
            if (!info.canEdit) return;
            const $menu = $("<div class='dropdown'><button type='button' class='btn btn-tool' data-toggle='dropdown' aria-haspopup='true' aria-expanded='false'><i class='fas fa-ellipsis-v'></i></button><div class='dropdown-menu dropdown-menu-right'></div></div>").appendTo($card);
            $menu.find("button").attr("aria-label", "Actions for " + one.name);
            const item = (text, cls, run) => $("<button type='button' class='dropdown-item'>").addClass(cls).text(text).on("click", run).appendTo($menu.find(".dropdown-menu"));
            item("Edit", "labelEdit", () => edit(one.id));
            item("Duplicate", "labelDuplicate", () => post("save", {name: (one.name + " copy").slice(0, 100), design: JSON.stringify(one.design)}).then(made => edit(made.labelTemplates_id)).catch(failed));
            item("Delete", "labelDelete text-danger", () => bootbox.confirm("Delete the template \"" + Labels.escape(one.name) + "\"?", yes => {
                if (yes) post("delete", {labelTemplates_id: one.id}).then(() => {
                    info.templates.splice(info.templates.indexOf(one), 1);
                    if (template === one) template = info.templates[0] || null;
                    listTemplates();
                    show();
                }).catch(failed);
            }));
        });
        if (!info.templates.length) $list.append("<p class='text-muted m-2'>No templates</p>");
    }
    const edit = id => { location.href = root + "/maintenance/labelDesigner.php?id=" + id + (assets()[0] ? "&asset=" + assets()[0] : ""); };
    function choose(one) {
        template = one;
        try { localStorage.setItem(storeKey, one.id); } catch (e) {}
        listTemplates();
        fetchLabels();
    }

    $("#labelNew").on("click", function () {
        const options = info.rolls.map(([group, sizes], g) => "<optgroup label='" + Labels.escape(group) + "'>" + sizes.map((one, i) => "<option value='roll-" + g + "-" + i + "'>" + Labels.escape(one[0]) + "</option>").join("") + "</optgroup>").join("")
            + "<optgroup label='A4 sheets'>" + info.sheets.map((name, i) => "<option value='sheet-" + i + "'>" + Labels.escape(name) + "</option>").join("") + "</optgroup><option value='own'>Own size</option>";
        const $form = $("<form autocomplete='off'><div class='form-group'><label for='labelNewName'>Name</label><input class='form-control' id='labelNewName' maxlength='100' required></div>"
            + "<div class='form-group'><label for='labelNewSize'>Size</label><select class='form-control' id='labelNewSize'>" + options + "</select></div>"
            + "<div class='form-row labelNewOwn d-none'><div class='form-group col'><label for='labelNewW'>Width in mm</label><input type='number' step='0.1' min='5' max='1000' class='form-control' id='labelNewW' value='57'></div><div class='form-group col'><label for='labelNewH'>Height in mm</label><input type='number' step='0.1' min='5' max='1000' class='form-control' id='labelNewH' value='32'></div></div>"
            + "<div class='form-row'><div class='form-group col labelNewTurn'><label for='labelNewTurn'>Orientation</label><select class='form-control' id='labelNewTurn'><option value='0'>Sideways</option><option value='1'>Upright</option></select></div>"
            + "<div class='form-group col'><label for='labelNewDpi'>Printer</label><select class='form-control' id='labelNewDpi'><option value='203'>203 dpi</option><option value='300'>300 dpi</option><option value='600'>600 dpi</option></select></div></div>"
            + "<div class='form-group mb-0'><label for='labelNewLayout'>Start with</label><select class='form-control' id='labelNewLayout'>" + Object.entries(info.layouts).map(([key, name]) => "<option value='" + key + "'>" + Labels.escape(name) + "</option>").join("") + "</select></div><button type='submit' class='d-none' tabindex='-1'></button></form>");
        const changed = () => {
            const kind = $form.find("#labelNewSize").val();
            $form.find(".labelNewOwn").toggleClass("d-none", kind !== "own");
            $form.find(".labelNewTurn").toggleClass("d-none", !kind.startsWith("roll"));
        };
        $form.on("change", "#labelNewSize", function () { changed(); $form.find("#labelNewDpi").val(this.value.startsWith("sheet") ? "600" : /Brother|P-touch|Dymo/.test($(this).find(":selected").parent().attr("label")) ? "300" : "203"); });
        changed();
        const submit = function () {
            if (!$form[0].reportValidity()) return false;
            const [kind, a, b] = $form.find("#labelNewSize").val().split("-"), data = {name: $form.find("#labelNewName").val(), layout: $form.find("#labelNewLayout").val(), dpi: $form.find("#labelNewDpi").val()};
            if (kind === "sheet") data.sheet = a;
            else {
                let [w, h] = kind === "roll" ? info.rolls[a][1][b].slice(1) : [$form.find("#labelNewW").val(), $form.find("#labelNewH").val()];
                if (kind === "roll" && (Number($form.find("#labelNewTurn").val()) === 1) === (w > h)) [w, h] = [h, w];
                Object.assign(data, {w: w, h: h});
            }
            post("save", data).then(made => edit(made.labelTemplates_id)).catch(failed);
            return false;
        };
        $form.on("submit", event => { event.preventDefault(); submit(); });
        bootbox.dialog({title: "New template", message: $form, onEscape: true, buttons: {cancel: {label: "Cancel", className: "btn-default"}, ok: {label: "Create", className: "btn-primary", callback: submit}}})
            .on("shown.bs.modal", () => $form.find("#labelNewName").trigger("focus"));
    });

    /* ---- What is printed ---- */

    /** The labels as they would be printed. Only an export (create) gives assets codes they don't have yet */
    function fetchLabels() {
        const current = ++asked, ids = assets();
        $("#labelAssetCount").text(ids.length || "");
        if (!template || !(ids.length || number("#blanksInput", 0, 500))) { labels = []; return show(); }
        post("data", {ids: ids.join(","), types: Labels.codeTypes(template.design).join(","), blanks: number("#blanksInput", 0, 500)}).then(answer => {
            if (current !== asked) return;
            labels = answer.labels;
            shown = 0;
            show();
        }).catch(error => { if (current === asked) toast.fire({type: "error", title: error.message}); });
    }

    async function show() {
        const $preview = $("#labelPreview");
        $("#labelStartGroup").toggleClass("d-none", !template || Labels.places(template.design) < 2);
        if (!template) { $preview.empty(); $("#labelOpen, #labelDownload").prop("disabled", true); $("#labelPager").addClass("invisible"); return; }
        $("#labelStart").attr("max", Labels.places(template.design));
        await Labels.prepareImages(template.design, info.logo);
        const wrong = Labels.problems(template.design, labels), good = labels.filter(values => !wrong.some(one => one.values === values));
        const list = labels.length ? repeated(good) : [], pages = Labels.pages(template.design, list, skip());
        shown = Math.max(0, Math.min(shown, pages.length - 1));
        $preview.html(pages.length ? "<div class='labelPaper'>" + Labels.pageSvg(template.design, pages[shown]) + "</div>" : "<p class='text-muted text-center my-4'>" + (labels.length ? "Nothing can be printed" : "No assets chosen") + "</p>");
        $preview.find("svg").css("max-width", Math.round(template.design.page.w * 8) + "px");
        $("#labelPager").toggleClass("invisible", !pages.length);
        $("#labelPages").text("Page " + (shown + 1) + " of " + pages.length + " · " + list.length + (list.length === 1 ? " label" : " labels"));
        $("#labelPager [data-page=-1]").prop("disabled", shown === 0);
        $("#labelPager [data-page=1]").prop("disabled", shown >= pages.length - 1);
        $("#labelOpen, #labelDownload").prop("disabled", !list.length);
        const fine = Labels.risky(template.design, good), ids = some => some.slice(0, 5).map(values => values["Asset ID"] || "without ID").join(", ") + (some.length > 5 ? " …" : "");
        const left = !wrong.length ? "" : wrong.length + (wrong.length === 1 ? " asset is" : " assets are") + " left out: "
            + wrong.slice(0, 5).map(one => (one.values["Asset ID"] || "without ID") + " (" + one.error + ")").join(", ") + (wrong.length > 5 ? " …" : "") + ".";
        $("#labelProblems").toggleClass("d-none", !left && !fine.length).text([left, fine.length ? "Code may be too fine to scan: " + ids(fine) + "." : ""].filter(Boolean).join(" "));
    }
    $("#labelPager").on("click", "[data-page]", function () { shown += Number($(this).data("page")); show(); });
    $("#labelCopies, #labelStart").on("input change", show);
    let timer;
    $("#blanksInput").on("input change", () => { clearTimeout(timer); timer = setTimeout(fetchLabels, 300); });
    $("#assetSearch").on("change", fetchLabels);
    $("#labelClear").on("click", () => $("#assetSearch").val(null).trigger("change"));

    /** The PDF of what the preview shows */
    async function make() {
        const design = template.design, good = labels.filter(values => !Labels.draw(design, values, 0, 0).notes.some(note => note && note.error));
        const ids = good.filter(values => values.id).map(values => values.id), blank = good.filter(values => !values.id);
        const answer = ids.length ? await post("data", {ids: ids.join(","), types: Labels.codeTypes(design).join(","), create: 1}) : {labels: []};
        return Labels.pdf(design, repeated(answer.labels.concat(blank)), skip());
    }
    const busy = on => $("#labelOpen, #labelDownload").prop("disabled", on);
    $("#labelOpen").on("click", function () {
        // Opened now, as browsers only allow it with the click
        const tab = window.open("", "_blank");
        busy(true);
        make().then(doc => {
            const url = doc.output("bloburl");
            if (tab) tab.location.href = url; else location.href = url;
        }).catch(error => { if (tab) tab.close(); failed(error); }).finally(() => busy(false));
    });
    $("#labelDownload").on("click", function () {
        busy(true);
        make().then(doc => doc.save((template.name.replace(/×/g, "x").replace(/[^\p{L}\p{N}._ -]/gu, "").trim() || "Labels") + ".pdf")).catch(failed).finally(() => busy(false));
    });
    $(".labelTable").on("click", function () {
        if (!assets().length) return void toast.fire({type: "info", title: "Choose assets first"});
        window.open(root + "/maintenance/barcodePrint.php?barcodeType=" + $(this).data("type") + "&ids=" + assets().join(","), "_blank");
    });

    Labels.load($page.data("assets")).then(async function () {
        for (const one of info.templates) await Labels.prepareImages(one.design, info.logo);
        let last = null;
        try { last = localStorage.getItem(storeKey); } catch (e) {}
        const wanted = new URLSearchParams(location.search).get("template") || last;
        template = info.templates.find(one => String(one.id) === String(wanted)) || info.templates[0] || null;
        listTemplates();
        fetchLabels();
        show();
        $page.attr("data-ready", "1");
    }).catch(failed);
});
