/* The material list of a job (project/material). The server renders it; this saves changes and then fetches the list again, so it never works out prices or stock itself */
$(function () {
    if (!$("#material").length) return;
    const project = $("#material").data("project");
    const placeKey = "adamrms.material." + project;
    const toast = Swal.mixin({toast: true, position: "top-end", showConfirmButton: false, timer: 3500});
    const escapeHtml = text => $("<div>").text(text === null || text === undefined ? "" : text).html();
    const store = {
        get: () => { try { return JSON.parse(localStorage.getItem(placeKey)) || {}; } catch (e) { return {}; } },
        set: values => { try { localStorage.setItem(placeKey, JSON.stringify(Object.assign(store.get(), values))); } catch (e) {} }
    };
    let busy = false;
    let otherTabsOutdated = false; // Finance, dispatch... show figures that a change here made old

    /* ---- Saving and showing the list again ---- */

    function post(endpoint, data, done) {
        if (busy) return;
        busy = true;
        $("#material").css("opacity", .6);
        const finished = () => { busy = false; $("#material").css("opacity", ""); };
        let saved = false;
        ajaxcall("projects/material/" + endpoint + ".php", Object.assign({projects_id: project}, data), function (result) {
            saved = true;
            finished();
            otherTabsOutdated = true;
            if (done) done(result.response); else reload(shortNote(result.response));
        }, false);
        $(document).one("ajaxComplete", () => { if (!saved) finished(); });
    }

    function shortNote(response) {
        const short = (response.short || []).reduce((sum, line) => sum + line.short, 0);
        if (!short && response.othersShort) return {type: "warning", title: "Saved. Other jobs are " + response.othersShort + " short now"};
        return short ? {type: "warning", title: "Saved, but " + short + " short"} : {type: "success", title: "Saved"};
    }

    function reload(note) {
        const open = $(".materialToggle[aria-expanded=true]").map(function () { return $(this).closest("tr").data("line"); }).get();
        const search = $("#materialAddSearch").is(":focus"), addTo = $("#materialAddTo").val(), scroll = $(window).scrollTop();
        $.get(location.pathname, {id: project, part: "material"}, function (html) {
            $("#material").replaceWith(html);
            open.forEach(id => showUnits($("#materialLine" + id), true));
            if (addTo) $("#materialAddTo").val(addTo);
            if (search) $("#materialAddSearch").trigger("focus");
            show();
            $(window).scrollTop(scroll);
            if (note) toast.fire(note);
        }).fail(() => location.reload());
    }

    /* Bootstrap ignores hiding a dialog that is still opening, so then it's hidden once it is open */
    function close(dialog) {
        dialog.one("shown.bs.modal", () => dialog.modal("hide"));
        dialog.modal("hide");
    }

    /* ---- Fields typed into the list, saved together by the Save bar ---- */

    const changed = $field => String($field.val()) !== ($field.attr("data-original") || "");
    const formats = {quantity: /^\d{1,5}([.,]\d{1,2})?$/, customPrice: /^(-?\d{1,9}([.,]\d{1,4})?)?$/, discount: /^(\d{1,3}([.,]\d{1,2})?)?$/, name: /\S/, comment: /^/};
    const number = value => parseFloat(String(value).replace(",", "."));

    function isValid($field) {
        const name = $field.data("field"), value = String($field.val()).trim();
        if (!formats[name].test(value)) return false;
        if (name === "quantity") return number(value) > 0 && ($field.closest("tr").data("kind") === "text" || Number.isInteger(number(value)));
        return name !== "discount" || value === "" || number(value) <= 100;
    }

    function refreshSaveBar() {
        const lines = new Set();
        $(".materialField").each(function () {
            const is = changed($(this));
            $(this).toggleClass("is-changed", is);
            if (is) lines.add($(this).closest("tr").data("line"));
        });
        $("#materialSaveCount").text(lines.size + " line" + (lines.size === 1 ? "" : "s") + " changed");
        $("#materialSaveBar").toggleClass("d-none", !lines.size);
        return lines.size;
    }

    function save() {
        const lines = {};
        let $invalid = $();
        $(".materialField").filter(function () { return changed($(this)); }).each(function () {
            const $field = $(this), id = $field.closest("tr").data("line");
            if (!isValid($field)) { $invalid = $invalid.add($field); return; }
            (lines[id] = lines[id] || {id: id})[$field.data("field")] = String($field.val()).trim();
        });
        if ($invalid.length) {
            $invalid.addClass("is-invalid").first().trigger("focus");
            toast.fire({type: "error", title: "Check the marked fields: whole numbers for assets, prices like 12.50, discounts from 0 to 100"});
            return;
        }
        if (Object.keys(lines).length) post("edit", {changes: JSON.stringify(Object.values(lines))});
    }

    $(document).on("input change", ".materialField", function () { $(this).removeClass("is-invalid"); refreshSaveBar(); });
    $(document).on("keydown", ".materialField", function (event) {
        if (event.key === "Enter") { event.preventDefault(); save(); }
        if (event.key === "Escape") { $(this).val($(this).attr("data-original") || "").trigger("change"); }
    });
    $(document).on("click", "#materialSave", save);
    $(document).on("click", "#materialDiscard", function () {
        $(".materialField").each(function () { $(this).val($(this).attr("data-original") || "").removeClass("is-invalid"); });
        refreshSaveBar();
    });
    $(window).on("beforeunload", () => refreshSaveBar() ? "You have unsaved changes to the material list" : undefined);
    /* Anything else that changes the list reloads it, which would drop what is typed */
    function ready() {
        if (!refreshSaveBar()) return true;
        toast.fire({type: "info", title: "Save or discard your changes first"});
        return false;
    }

    /* ---- Adding material ---- */

    let searchTimer, searchNumber = 0, results = [];

    function addQuantity() { return Math.max(1, parseInt($("#materialAddQuantity").val(), 10) || 1); }

    function closeResults() {
        results = [];
        $("#materialAddResults").removeClass("show").empty();
        $("#materialAddSearch").attr("aria-expanded", "false").removeAttr("aria-activedescendant");
    }

    function search(then) {
        const term = $("#materialAddSearch").val().trim(), current = ++searchNumber;
        if (!term) { closeResults(); return; }
        $.post($("#material").data("api") + "search.php", {projects_id: project, term: term}, function (answer) {
            if (current !== searchNumber) return;
            if (!answer.result) { closeResults(); return; }
            const packages = (answer.response.packages || []).map(item => ({package: item}));
            results = (answer.response.asset ? [{asset: answer.response.asset}] : []).concat(packages.filter(entry => entry.package.exact), answer.response.types.map(type => ({type: type})), packages.filter(entry => !entry.package.exact));
            $("#materialAddResults").html(results.map(function (entry, index) {
                let name, side;
                if (entry.package) {
                    name = "<i class='fas fa-box-open text-muted mr-1'></i><b>" + escapeHtml(entry.package.name) + "</b> <span class='text-muted'>package</span>";
                    side = "<span class='text-muted'>" + entry.package.types + (entry.package.types == 1 ? " type" : " types") + "</span>";
                } else if (entry.asset) {
                    name = "<b>" + escapeHtml(entry.asset.tag) + "</b> " + escapeHtml(entry.asset.name);
                    side = entry.asset.reason ? "<span class='text-danger'>" + escapeHtml(entry.asset.reason) + "</span>" : "<span class='text-success'>this asset</span>";
                } else {
                    const type = entry.type, enough = type.free >= addQuantity();
                    name = "<b>" + escapeHtml(type.name) + "</b> <span class='text-muted'>" + escapeHtml(type.category) + "</span>";
                    side = "<span class='" + (enough ? "text-success" : "text-danger") + "'>" + type.free + " of " + type.owned + " free</span>" + (type.held ? " <span class='text-muted'>(" + type.held + " reserved)</span>" : "");
                }
                return "<button type='button' class='dropdown-item d-flex justify-content-between' role='option' id='materialAddResult" + index + "' data-index='" + index + "'><span>" + name + "</span><span class='ml-3 text-nowrap small'>" + side + "</span></button>";
            }).join("") || "<span class='dropdown-item-text text-muted'>Nothing found</span>").addClass("show");
            $("#materialAddSearch").attr("aria-expanded", "true").data("searched", $("#materialAddSearch").val());
            highlight(0);
            if (then) then();
        });
    }

    function highlight(index) {
        const $items = $("#materialAddResults .dropdown-item").removeClass("active").attr("aria-selected", "false");
        if (!$items.length) return;
        const $item = $items.eq((index + $items.length) % $items.length).addClass("active").attr("aria-selected", "true");
        $item[0].scrollIntoView({block: "nearest"});
        $("#materialAddSearch").attr("aria-activedescendant", $item.attr("id"));
    }

    function add(entry) {
        if (!entry || !ready()) return;
        const data = {projectsSections_id: $("#materialAddTo").val() || ""};
        if (entry.asset) data.assets_id = [entry.asset.id];
        else if (entry.package) { data.packages_id = entry.package.id; data.quantity = addQuantity(); }
        else { data.assetTypes_id = entry.type.id; data.quantity = addQuantity(); }
        closeResults();
        const send = function () {
            post("add", data, function (response) {
                $("#materialAddSearch").val("").trigger("focus");
                reload(shortNote(response));
            });
        };
        if (!entry.type || !entry.type.extras || !entry.type.extras.length) { send(); return; }
        /* Optional accessories are offered, not added */
        const $form = $("<form>").append(entry.type.extras.map((extra, index) => "<div class='custom-control custom-checkbox'><input type='checkbox' class='custom-control-input' id='materialExtra" + index + "' value='" + extra.id + "'>"
            + "<label class='custom-control-label' for='materialExtra" + index + "'>" + (extra.quantity * data.quantity) + "× " + escapeHtml(extra.name) + "</label></div>").join(""));
        bootbox.dialog({
            title: "Add extras for " + escapeHtml(entry.type.name) + "?", message: $form, onEscape: true,
            buttons: {
                cancel: {label: "Cancel", className: "btn-default"},
                confirm: {label: "Add", className: "btn-primary", callback: function () {
                    data.extras = $form.find(":checked").map(function () { return this.value; }).get();
                    send();
                }}
            }
        });
    }

    $(document).on("input", "#materialAddSearch", function () { clearTimeout(searchTimer); searchTimer = setTimeout(search, 200); });
    $(document).on("keydown", "#materialAddSearch", function (event) {
        const active = $("#materialAddResults .active").data("index");
        if (event.key === "ArrowDown" || event.key === "ArrowUp") { event.preventDefault(); highlight((active || 0) + (event.key === "ArrowDown" ? 1 : -1)); }
        else if (event.key === "Escape") closeResults();
        else if (event.key === "Enter") {
            event.preventDefault();
            clearTimeout(searchTimer);
            // A barcode scanner types and presses Enter faster than the search answers. Without a list to choose from, only an exact tag is added
            if (active !== undefined && $(this).data("searched") === $(this).val()) add(results[active]);
            else search(() => { if (results[0] && (results[0].asset || (results[0].package && results[0].package.exact == 1))) add(results[0]); });
        }
    });
    $(document).on("input", "#materialAddQuantity", () => { if (results.length) search(); });
    $(document).on("click", "#materialAddResults .dropdown-item", function () { add(results[$(this).data("index")]); });
    $(document).on("click", event => { if (!$(event.target).closest(".materialAdd").length) closeResults(); });

    /* ---- Free text and sections ---- */

    function addText(section) {
        if (!ready()) return;
        const money = $("#material .materialMoney").length > 0;
        const $form = $("<form autocomplete='off'><div class='form-group'><label for='materialTextName'>Text</label><input class='form-control' id='materialTextName' name='name' maxlength='200' required placeholder='e.g. Cable package, rigging point'></div>"
            + "<div class='form-row'><div class='form-group col'><label for='materialTextQuantity'>Quantity</label><input class='form-control' id='materialTextQuantity' name='quantity' inputmode='decimal' value='1'></div>"
            + (money ? "<div class='form-group col'><label for='materialTextPrice'>Price each</label><input class='form-control' id='materialTextPrice' name='customPrice' inputmode='decimal' placeholder='0.00'></div><div class='form-group col'><label for='materialTextDiscount'>Discount in %</label><input class='form-control' id='materialTextDiscount' name='discount' inputmode='decimal' placeholder='0'></div>" : "")
            + "<div class='form-group col'><label for='materialTextMass'>Mass each in kg</label><input class='form-control' id='materialTextMass' name='mass' inputmode='decimal'></div></div>"
            + "<div class='form-group mb-0'><label for='materialTextComment'>Comment</label><input class='form-control' id='materialTextComment' name='comment' maxlength='500'></div></form>");
        const submit = function () {
            if (!$form[0].reportValidity()) return false;
            const data = {projectsSections_id: section || ""};
            $form.serializeArray().forEach(field => { data[field.name] = field.value; });
            post("addText", data, response => { close(dialog); reload(shortNote(response)); });
            return false;
        };
        const dialog = bootbox.dialog({title: "Add free text", message: $form, onEscape: true, buttons: {cancel: {label: "Cancel", className: "btn-default"}, ok: {label: "Add", className: "btn-primary", callback: submit}}, onShown: () => $form.find("[name=name]").trigger("focus")});
        $form.on("submit", event => { event.preventDefault(); submit(); });
    }
    $(document).on("click", "#materialAddText", () => addText($("#materialAddTo").val()));
    $(document).on("click", ".materialSectionText", function () { addText($(this).closest("tbody").data("section")); });

    function nameSection(title, value, id) {
        if (!ready()) return;
        bootbox.prompt({title: title, value: value, maxlength: 100, callback: function (name) {
            if (name === null) return;
            if (!name.trim()) return false;
            post("saveSection", {name: name, projectsSections_id: id || ""});
        }});
    }
    $(document).on("click", "#materialAddSection", () => nameSection("Name of the new section", "", null));
    $(document).on("click", ".materialSectionRename", function () {
        const $section = $(this).closest("tbody");
        nameSection("Rename section", $section.find(".materialSectionName").text(), $section.data("section"));
    });
    $(document).on("click", ".materialSectionMove", function () {
        if (!ready()) return;
        const order = $(".materialSection[data-section!='']").map(function () { return $(this).data("section"); }).get();
        const from = order.indexOf($(this).closest("tbody").data("section")), to = from + $(this).data("move");
        if (to < 0 || to >= order.length) return;
        order.splice(to, 0, order.splice(from, 1)[0]);
        post("sortSections", {order: order});
    });
    $(document).on("click", ".materialSectionDelete", function () {
        if (!ready()) return;
        const $section = $(this).closest("tbody");
        bootbox.confirm("Remove the section \"" + escapeHtml($section.find(".materialSectionName").text()) + "\"? What is in it stays on the job.", yes => { if (yes) post("deleteSection", {projectsSections_id: $section.data("section")}); });
    });

    /* ---- Selected lines and assets ---- */

    const lines = () => $(".materialLineCheck:checked").map(function () { return $(this).closest("tr").data("line"); }).get();
    const units = () => $(".materialUnitCheck:checked").map(function () { return $(this).closest("tr").data("unit"); }).get();

    function showSelection() {
        const lineCount = lines().length, unitCount = units().length;
        $("#materialSelection").toggleClass("d-none", !lineCount && !unitCount);
        $("#materialSelectionCount").text([lineCount ? lineCount + " line" + (lineCount === 1 ? "" : "s") : "", unitCount ? unitCount + " asset" + (unitCount === 1 ? "" : "s") : ""].filter(Boolean).join(", "));
        $(".materialForLines").toggleClass("d-none", !lineCount);
        $(".materialForUnits").toggleClass("d-none", !unitCount);
        $("#materialAll").prop("checked", lineCount > 0 && lineCount === $(".materialLineCheck:visible").length);
    }
    $(document).on("change", "#materialAll", function () {
        $(".materialLineCheck").prop("checked", false).filter(":visible").prop("checked", this.checked).trigger("change");
    });
    $(document).on("change", ".materialLineCheck", function () {
        // Its assets are selected with it, for the status and unchoose buttons, unless the filter hides them
        $(".materialUnit[data-line='" + $(this).closest("tr").data("line") + "']:not(.filtered) .materialUnitCheck").prop("checked", this.checked);
        showSelection();
    });
    $(document).on("change", ".materialUnitCheck", showSelection);

    $(document).on("click", ".materialFill", function () {
        const $button = $(this), ids = lines();
        bootbox.prompt({title: $button.data("title"), message: "<p>" + $button.data("help") + "</p>", callback: function (value) {
            if (value === null) return;
            ids.forEach(id => $("#materialLine" + id + " .materialField[data-field='" + $button.data("field") + "']").val(value));
            const count = refreshSaveBar();
            if (count) toast.fire({type: "info", title: "Filled in - press Save"});
        }});
    });
    $(document).on("click", "#materialMove", function () {
        if (!ready()) return;
        const ids = lines();
        bootbox.prompt({title: "Move to section", inputType: "select", inputOptions: sections(), callback: function (section) {
            if (section !== null) post("move", {projectsLines_id: ids, projectsSections_id: section});
        }});
    });
    function sections() {
        return [{text: "No section", value: "0"}].concat($(".materialSection[data-section!='']").map(function () {
            return {text: $(this).find("> .materialSectionRow b").first().text(), value: String($(this).data("section"))};
        }).get());
    }
    $(document).on("click", "#materialRemove", function () {
        if (!ready()) return;
        const ids = lines();
        bootbox.confirm({message: "Remove " + (ids.length === 1 ? "this line" : "these " + ids.length + " lines") + " and what comes with " + (ids.length === 1 ? "it" : "them") + "?", buttons: {confirm: {label: "Remove", className: "btn-danger"}, cancel: {label: "Cancel", className: "btn-default"}},
            callback: yes => { if (yes) post("remove", {projectsLines_id: ids}); }});
    });
    $(document).on("click", "#materialRelease", function () { if (ready()) post("releaseUnits", {assetsAssignments_id: units()}); });
    $(document).on("click", "#materialStatus", function () {
        if (!ready()) return;
        const ids = units();
        if (!ids.length) { toast.fire({type: "info", title: "No assets are chosen for these lines yet"}); return; }
        bootbox.prompt({title: "Status of " + ids.length + " asset" + (ids.length === 1 ? "" : "s"), inputType: "select", inputOptions: JSON.parse($("#materialStatuses").text()), callback: function (status) {
            if (status) ajaxcall("projects/assets/setStatus.php", {assetsAssignments_id: ids, assetsAssignments_status: status}, function () { otherTabsOutdated = true; reload({type: "success", title: "Saved"}); });
        }});
    });

    /* ---- Choosing assets ---- */

    function showUnits($line, open) {
        $line.find(".materialToggle").attr("aria-expanded", open ? "true" : "false");
        $(".materialUnit[data-line='" + $line.data("line") + "']").each(function () { $(this).toggleClass("d-none", !open || $(this).hasClass("filtered")); });
    }
    $(document).on("click", ".materialToggle", function () { showUnits($(this).closest("tr"), $(this).attr("aria-expanded") !== "true"); });
    $(document).on("click", "#materialExpand", function () {
        const open = $(".materialToggle[aria-expanded=false]").length > 0;
        $(".materialToggle").each(function () { showUnits($(this).closest("tr"), open); });
    });

    function loadUnits(line, show) {
        ajaxcall("projects/material/units.php", {projects_id: project, projectsLines_id: line}, result => show(result.response), false);
    }
    const unitLabel = unit => "<b>" + escapeHtml(unit.tag) + "</b>" + (unit.storage ? " <span class='text-muted small'>" + escapeHtml(unit.storage) + "</span>" : "") + (unit.notes ? " <span class='text-muted small'>" + escapeHtml(unit.notes) + "</span>" : "") + (unit.reason ? " <span class='text-danger small'>" + escapeHtml(unit.reason) + "</span>" : "");

    $(document).on("click", ".materialChoose", function () {
        if (!ready()) return;
        const line = $(this).closest("tr").data("line");
        loadUnits(line, function (data) {
            const $list = $("<div><div class='form-inline mb-2'><input class='form-control form-control-sm mr-3' id='materialUnitFind' placeholder='Type or scan a tag' aria-label='Find a tag'><span id='materialUnitCount'></span></div><div class='materialUnitsDialog'></div></div>");
            $list.find(".materialUnitsDialog").html(data.units.map(unit => "<div class='custom-control custom-checkbox materialUnitOption'><input type='checkbox' class='custom-control-input' id='materialUnit" + unit.assets_id + "' value='" + unit.assets_id + "' data-tag='" + escapeHtml(unit.tag).toLowerCase().replace(/'/g, "&#39;") + "' data-chosen='" + (unit.assetsAssignments_id || "") + "'"
                + (unit.assetsAssignments_id ? " checked" : "") + (unit.reason ? " disabled" : "") + "><label class='custom-control-label' for='materialUnit" + unit.assets_id + "'>" + unitLabel(unit) + "</label></div>").join(""));
            const count = function () {
                const chosen = $list.find(":checkbox:checked").length;
                $list.find("#materialUnitCount").text(chosen + " of " + data.quantity + " chosen").toggleClass("text-danger", chosen > data.quantity);
                return chosen <= data.quantity;
            };
            count();
            $list.on("change", ":checkbox", count);
            $list.on("input", "#materialUnitFind", function () {
                const text = this.value.trim().toLowerCase();
                $list.find(".materialUnitOption").each(function () { $(this).toggle($(this).text().toLowerCase().includes(text)); });
            });
            $list.on("keydown", "#materialUnitFind", function (event) {
                if (event.key !== "Enter") return;
                event.preventDefault();
                const $match = $list.find(":checkbox:enabled").filter((i, box) => $(box).data("tag").toString() === this.value.trim().toLowerCase());
                if ($match.length) { $match.prop("checked", true).trigger("change"); $(this).val("").trigger("input"); }
                else toast.fire({type: "error", title: "This tag can't be chosen here"});
            });
            const dialog = bootbox.dialog({title: "Choose assets", message: $list, onEscape: true, onShown: () => $list.find("#materialUnitFind").trigger("focus"), buttons: {cancel: {label: "Cancel", className: "btn-default"}, ok: {label: "Save", className: "btn-primary", callback: function () {
                if (!count()) return false;
                const release = $list.find(":checkbox:not(:checked)").filter((i, box) => $(box).data("chosen")).map((i, box) => $(box).data("chosen")).get();
                const choose = $list.find(":checkbox:checked").filter((i, box) => !$(box).data("chosen")).map((i, box) => box.value).get();
                if (!release.length && !choose.length) return true;
                post("setUnits", {projectsLines_id: line, release: release, choose: choose}, response => { close(dialog); reload(shortNote(response)); });
                return false;
            }}}});
        });
    });
    $(document).on("click", ".materialSwap", function () {
        if (!ready()) return;
        const $unit = $(this).closest("tr");
        loadUnits($unit.data("line"), function (data) {
            const free = data.units.filter(unit => !unit.assetsAssignments_id && !unit.reason);
            if (!free.length) { toast.fire({type: "info", title: "No other asset of this type is free"}); return; }
            bootbox.prompt({title: "Take another one instead", inputType: "select", inputOptions: free.map(unit => ({value: unit.assets_id, text: unit.tag + (unit.storage ? " (" + unit.storage + ")" : "")})), callback: function (asset) {
                if (asset) post("swapUnit", {assetsAssignments_id: $unit.data("unit"), assets_id: asset});
            }});
        });
    });

    /* ---- Sub-hire: units a supplier covers. Internal, never on client documents ---- */

    // The list fetched again after a change (?part=material) doesn't carry the suppliers, so they are kept from the first page
    let suppliers = [];
    if ($("#materialSuppliers").length) suppliers = JSON.parse($("#materialSuppliers").text());

    function subHireDialog(line, row, short, max) {
        const $material = $("#material"), costs = $material.data("costs") === 1;
        const data = row ? $(row).data() : {};
        const quantity = row ? data.count : Math.min(Math.max(short, 1), max);
        const options = ["<option value=''>No supplier</option>"].concat(suppliers.map(supplier => "<option value='" + supplier.value + "' data-secondary='" + escapeHtml(supplier.secondary || "") + "'" + (String(data.supplier) === String(supplier.value) ? " selected" : "") + ">" + escapeHtml(supplier.text) + "</option>")).join("");
        const field = (id, label, input) => "<div class='form-group col'><label for='materialSubHire" + id + "'>" + label + "</label>" + input + "</div>";
        const input = (id, type, value, extra) => "<input class='form-control' id='materialSubHire" + id + "' name='" + id + "' type='" + type + "' value='" + escapeHtml(value === undefined ? "" : value) + "' " + (extra || "") + ">";
        const $form = $("<form autocomplete='off'><p class='small text-muted'><span class='badge badge-secondary'>internal</span> The client doesn't see sub-hires. They still pay the line's price.</p>"
            + (suppliers.length ? "" : "<p class='small text-muted'>Mark clients as suppliers on the Clients page to choose one here.</p>")
            + "<div class='form-row'>" + field("quantity", "Quantity (of " + max + ")", input("quantity", "number", quantity, "min='1' max='" + max + "' required"))
            + field("clients_id", "Supplier", "<select class='form-control' id='materialSubHireclients_id' name='clients_id' data-picker='client'>" + options + "</select>")
            + field("reference", "Their reference", input("reference", "text", data.reference, "maxlength='100'")) + "</div>"
            + "<div class='form-row'>" + field("pickup", "Pick-up", input("pickup", "datetime-local", row ? data.pickup : $material.data("deliverStart"))) + field("return", "Return", input("return", "datetime-local", row ? data.return : $material.data("deliverEnd")))
            + (costs ? field("cost", "Cost of the whole sub-hire", input("cost", "text", data.cost, "inputmode='decimal' placeholder='0.00'")) : "") + "</div>"
            + "<div class='form-group mb-0'><label for='materialSubHirecomment'>Comment</label>" + input("comment", "text", data.comment, "maxlength='2000'") + "</div></form>");
        const submit = function () {
            if (!$form[0].reportValidity()) return false;
            const values = {projectsLines_id: line, projectsSubHires_id: row ? data.subhire : ""};
            $form.serializeArray().forEach(item => { values[item.name] = item.value; });
            ["pickup", "return"].forEach(name => { values[name] = (values[name] || "").replace("T", " "); });
            post("subHire", values, response => { close(dialog); reload(shortNote(response)); });
            return false;
        };
        const dialog = bootbox.dialog({title: row ? "Change the sub-hire" : "Sub-hire from a supplier", message: $form, onEscape: true, buttons: {cancel: {label: "Cancel", className: "btn-default"}, ok: {label: "Save", className: "btn-primary", callback: submit}}});
        $form.on("submit", event => { event.preventDefault(); submit(); });
    }
    $(document).on("click", ".materialSubHire", function () {
        if (!ready()) return;
        const $row = $(this).closest("tr");
        subHireDialog($row.data("line"), null, parseInt($(this).data("short"), 10) || 0, parseInt($(this).data("quantity"), 10) || 1);
    });
    $(document).on("click", ".materialSubHireEdit", function () {
        if (!ready()) return;
        const $row = $(this).closest("tr");
        subHireDialog($row.data("line"), $row, 0, parseInt($row.data("quantity"), 10) || 1);
    });
    $(document).on("click", ".materialSubHireRemove", function () {
        if (!ready()) return;
        const id = $(this).closest("tr").data("subhire");
        bootbox.confirm("Remove this sub-hire?", yes => { if (yes) post("removeSubHire", {projectsSubHires_id: id}); });
    });

    /* ---- Status filter ---- */

    function applyFilter(remember) {
        const hidden = $(".materialFilter:not(:checked)").map(function () { return this.value; }).get();
        if (remember) store.set({hidden: hidden});
        $("#materialFilterBadge").text(hidden.length ? $(".materialFilter:checked").length + "/" + $(".materialFilter").length : "").toggleClass("d-none", !hidden.length);
        $(".materialUnit").each(function () { $(this).toggleClass("filtered", hidden.includes(String($(this).data("status")))); });
        $(".materialLine").each(function () {
            const $line = $(this), $units = $(".materialUnit[data-line='" + $line.data("line") + "']");
            const shown = !hidden.length || $units.not(".filtered").length > 0 || ($line.data("open") > 0 && !hidden.includes("-1"));
            $line.toggleClass("d-none", !shown).find(".materialLineCheck").prop("checked", false);
            if (remember || hidden.length) showUnits($line, hidden.length > 0 && shown);
        });
        $(".materialUnitCheck").prop("checked", false);
        $(".materialCategoryRow").each(function () {
            $(this).toggleClass("d-none", !$(this).nextUntil(".materialCategoryRow, .materialSectionRow", ".materialLine:not(.d-none)").length);
        });
        showSelection();
    }
    $(document).on("click", "#materialFilterMenu", event => event.stopPropagation());
    $(document).on("change", ".materialFilter", () => applyFilter(true));
    $(document).on("click", "#materialFilterAll", () => { $(".materialFilter").prop("checked", true); applyFilter(true); });

    /* ---- Total tab ---- */

    function showTypes($row, open) {
        $row.attr("aria-expanded", open ? "true" : "false");
        const $types = $(".materialTotalsType[data-key='" + $row.data("key") + "']").toggleClass("d-none", !open);
        if (!open) $types.each(function () { showLines($(this), false); });
    }
    function showLines($row, open) {
        $row.attr("aria-expanded", open ? "true" : "false");
        $(".materialTotalsLine[data-type='" + $row.data("type") + "']").toggleClass("d-none", !open);
    }
    $(document).on("click keydown", ".materialTotalsType", function (event) {
        if (event.type === "keydown" && event.key !== "Enter" && event.key !== " ") return;
        event.preventDefault();
        showLines($(this), $(this).attr("aria-expanded") !== "true");
    });
    $(document).on("click keydown", ".materialTotalsCategory", function (event) {
        if (event.type === "keydown" && event.key !== "Enter" && event.key !== " ") return;
        event.preventDefault();
        showTypes($(this), $(this).attr("aria-expanded") !== "true");
    });
    $(document).on("click", "#materialTotalsAll", function () {
        const open = $(".materialTotalsCategory[aria-expanded=false]").length > 0;
        $(".materialTotalsCategory").each(function () { showTypes($(this), open); });
        $(this).text(open ? "hide all" : "show all");
    });

    $(document).on("shown.bs.tab", "#materialTabList, #materialTabTotal", function () { store.set({tab: this.id}); });
    $(document).on("show.bs.tab", "#nav-bar a", function () { if (otherTabsOutdated && this.hash !== "#assets-view") { location.hash = this.hash; location.reload(); } });

    /** After the list was put on the page */
    function show() {
        const place = store.get();
        if (place.tab === "materialTabTotal") $("#materialTabTotal").tab("show");
        (place.hidden || []).forEach(value => $(".materialFilter[value='" + value + "']").prop("checked", false));
        if ((place.hidden || []).length) applyFilter(false);
        showSelection();
    }
    $(document).on("input", "#materialAddSearch", function () { $(this).removeData("searched"); });
    show();
});
