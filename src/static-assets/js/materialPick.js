/* Adding material to a job, shared by the job's Material tab (material.js) and the asset list (assets.twig), so booking
   from either does the same */
window.MaterialPick = (function () {
    const escapeHtml = text => $("<div>").text(text === null || text === undefined ? "" : text).html();

    /* What to say after material was added or changed. The names are escaped by the server */
    function shortNote(response) {
        response = response || {};
        if ((response.kept || []).length) return {type: "warning", title: "Saved. " + response.kept.join(", ") + " stays on the job, as it is packed, out or missing"};
        const short = (response.short || []).reduce((sum, line) => sum + line.short, 0);
        if (!short && response.othersShort) return {type: "warning", title: "Saved. Other jobs are " + response.othersShort + " short now"};
        return short ? {type: "warning", title: "Saved, but " + short + " short"} : {type: "success", title: "Saved"};
    }

    /* The same for one asset added, with what came with it */
    function assetNote(response, asset) {
        const note = shortNote(response);
        if (asset && ((response || {}).came || []).length) note.title += ". With it: " + response.came.join(", ");
        return note;
    }

    /**
     * Before an asset picked by clicking is added: when something comes along with it, that is said first
     * @param {{tag: string, name: string}} asset
     * @param post post(data, done(response)) to projects/material/add.php
     */
    function askCame(asset, data, post, yes, no) {
        post(Object.assign({preview: 1}, data), function (preview) {
            // Whoever answered "In case ..." has said what gets booked
            if (preview.inCase || !(preview.came || []).length) return yes(preview.inCase);
            bootbox.confirm({title: "Add " + escapeHtml(asset.tag) + " " + escapeHtml(asset.name), message: "<p class='mb-1'>Also booked with it:</p><ul class='mb-0' id='materialComesWith'>" + preview.came.map(item => "<li>" + item + "</li>").join("") + "</ul>",
                onEscape: true, buttons: {confirm: {label: "Add", className: "btn-primary"}, cancel: {label: "Cancel", className: "btn-default"}},
                callback: ok => { if (ok) yes(); else if (no) no(); }});
        });
    }

    /* Bootstrap ignores hiding a dialog that is still opening, so then it's hidden once it is open */
    function close(box) {
        box.one("shown.bs.modal", () => box.modal("hide"));
        box.modal("hide");
    }

    const quantityOf = $input => /^\d{1,5}$/.test(String($input.val()).trim()) ? parseInt($input.val(), 10) : 0;
    const day = date => Dates.dayMonth(date);

    /* Free stock on each day around the job, with the number wanted as a line */
    function chart(days, wanted) {
        const top = Math.max(1, wanted, ...days.map(d => d.free)), height = value => value / top * 56;
        const bars = days.map((d, i) => (d.job ? "<rect class='materialChartJob' x='" + (i * 10) + "' y='0' width='10' height='60'/>" : "")
            + "<rect class='" + (d.free < wanted ? "materialChartShort" : "materialChartFree") + "' x='" + (i * 10 + 1) + "' width='8' y='" + (60 - Math.max(2, height(d.free))) + "' height='" + Math.max(2, height(d.free)) + "'>"
            + "<title>" + day(d.date) + ": " + d.free + " free" + (d.job ? " (job)" : "") + "</title></rect>").join("");
        const line = wanted ? "<line class='materialChartWanted' x1='0' x2='" + (days.length * 10) + "' y1='" + (60 - height(wanted)) + "' y2='" + (60 - height(wanted)) + "'/>" : "";
        const job = days.filter(d => d.job), short = job.filter(d => d.free < wanted).length;
        const note = short ? "Not enough on " + short + " of the job's " + job.length + " day" + (job.length === 1 ? "" : "s") + " (red)" : "Enough on every day of the job";
        return "<div class='d-flex justify-content-between small text-muted'><span>Free per day, up to " + top + "</span><span" + (short ? " class='text-danger'" : "") + ">" + note + "</span></div>"
            + "<svg viewBox='0 0 " + (days.length * 10) + " 60' preserveAspectRatio='none' role='img' aria-label='" + note + "'>" + bars + line + "</svg>"
            + "<div class='d-flex justify-content-between small text-muted'><span>" + day(days[0].date) + "</span>"
            + (job.length ? "<span>Job (shaded): " + day(job[0].date) + (job.length > 1 ? " – " + day(job[job.length - 1].date) : "") + "</span>" : "")
            + "<span>" + day(days[days.length - 1].date) + "</span></div>";
    }

    const freeText = (free, short) => "<span class='" + (short > 0 ? "text-danger" : "text-muted") + "'>" + free + " free" + (short > 0 ? ", " + short + " short" : "") + "</span>";

    /**
     * The dialog for adding a type or a package to a job. data is pick.php's answer. options:
     * api (…/api/projects/material/), project, stockInstance, $sections (the select of the job's sections, may be empty),
     * quantity to start with, severalBusinesses, otherBusiness (its name, when not the job's own stock),
     * add(values, done(response)) books, added(response) after the dialog is gone, closed()
     */
    function dialog(data, options) {
        const isPackage = !!data.package, subject = isPackage ? data.package : data.type;
        const stockInstance = options.stockInstance, $sections = options.$sections;
        const $form = $("<form class='materialPick' autocomplete='off' novalidate><div class='form-row'>"
            + "<div class='form-group col-4 col-sm-3 mb-2'><label for='materialPickQuantity'>Quantity</label><input class='form-control' id='materialPickQuantity' inputmode='numeric' value='1'></div>"
            + ($sections.length ? "<div class='form-group col mb-2'><label for='materialPickSection'>Section</label><select class='form-control' id='materialPickSection'>" + $sections.html() + "</select></div>" : "")
            + "</div>"
            + (isPackage ? "<h6 class='font-weight-bold mt-2'>What is in it</h6><div id='materialPickContents'></div>"
                : "<p class='mb-2' id='materialPickStock' aria-live='polite'></p><div id='materialPickChart' class='materialChart mb-3'></div>"
                + "<div id='materialPickCase'></div><div id='materialPickReferences'></div><div id='materialPickWithUnits'></div>"
                + "<div id='materialPickAlternatives' class='d-none'><h6 class='font-weight-bold mt-3 mb-1'>Alternatives</h6><div id='materialPickOffers'></div>"
                + "<input type='search' class='form-control form-control-sm my-2' id='materialPickFind' placeholder='Search any other type as an alternative' aria-label='Search an alternative'>"
                + "<div id='materialPickFound'></div><div id='materialPickChosen'></div><p class='small mb-1' id='materialPickSummary' aria-live='polite'></p>"
                + "<div class='custom-control custom-checkbox'><input type='checkbox' class='custom-control-input' id='materialPickNote' checked><label class='custom-control-label small' for='materialPickNote'>Note on the line: \"Alternative for " + escapeHtml(data.type.name) + "\"</label></div></div>")
            + "<button type='submit' class='d-none' tabindex='-1'></button></form>");
        const $quantity = $form.find("#materialPickQuantity").val(options.quantity || 1);
        if ($sections.length) $form.find("#materialPickSection").val($sections.val()).on("change", function () { $sections.val(this.value); });

        /* The reference items as rows. Each follows its parent's quantity until another number is typed */
        const nodes = [];
        const rows = (items, parent, depth) => items.map(function (item) {
            const node = {item: item, parent: parent, checked: item.preTicked, edited: false, index: nodes.length};
            nodes.push(node);
            const id = "materialPickReference" + node.index;
            return "<div class='materialPickRow' data-index='" + node.index + "' data-type='" + item.id + "' style='padding-left: " + (depth * 1.5) + "rem'>"
                + "<div class='custom-control custom-checkbox'><input type='checkbox' class='custom-control-input' id='" + id + "'" + (item.preTicked ? " checked" : "") + "><label class='custom-control-label' for='" + id + "'>" + escapeHtml(item.name) + "</label></div>"
                + "<span class='small text-nowrap materialPickFree'></span><input class='form-control form-control-sm' inputmode='numeric' aria-label='Quantity of " + escapeHtml(item.name).replace(/'/g, "&#39;") + "'></div>" + rows(item.items, node, depth + 1);
        }).join("");
        /* What particular assets of the type bring along, which is only known once they are chosen */
        if (!isPackage && data.withUnits.length) $form.find("#materialPickWithUnits").html("<h6 class='font-weight-bold mt-2 mb-1'>Comes with particular assets</h6><p class='small text-muted mb-1'>Booked too when the asset is chosen or scanned.</p><ul class='small mb-2 pl-3'>"
            + data.withUnits.map(group => "<li><b>" + escapeHtml(group.tags.join(", ")) + (group.more ? " and " + group.more + " more" : "") + "</b>: " + group.items.map(escapeHtml).join(", ") + "</li>").join("") + "</ul>");

        /* Other types, or this one from another business, booked for what is short: picked here, booked with the Add button.
           Each is a type in one business's stock */
        const chosenOthers = [];
        let found = [], findTimer, findNumber = 0;
        const shortNow = () => Math.max(0, quantityOf($quantity) - data.free);
        const chosenSum = () => chosenOthers.reduce((sum, other) => sum + (other.quantity || 0), 0);
        const keyOfStock = other => other.id + "-" + other.stockInstance;
        const attribute = text => escapeHtml(text).replace(/'/g, "&#39;");
        const badge = other => other.business ? " <span class='badge badge-info'>" + escapeHtml(other.business) + "</span>" : "";
        const label = other => other.name + (other.business && other.stockInstance !== data.stockInstance ? " (" + other.business + ")" : "");
        const offerRow = (other, extra) => "<div class='materialPickRow' data-key='" + keyOfStock(other) + "'><span>" + escapeHtml(other.name) + badge(other) + " <span class='small " + (other.free > 0 ? "text-muted" : "text-danger") + "'>" + other.free + " free" + extra + "</span></span>"
            + "<button type='button' class='btn btn-sm btn-outline-primary materialPickAlternative' aria-label='Add alternative: " + attribute(label(other)) + "'>Add</button></div>";
        const notChosen = other => !chosenOthers.some(chosen => keyOfStock(chosen) === keyOfStock(other));
        const offers = function () {
            const short = shortNow();
            $form.find("#materialPickAlternatives").toggleClass("d-none", !short && !chosenOthers.length);
            $form.find("#materialPickOffers").html(data.alternatives.filter(notChosen).map(other => offerRow(other, other.marked ? " · named alternative" : "")).join("")
                || (data.alternatives.length ? "" : "<p class='small text-muted mb-0'>Nothing else of this category is free.</p>"));
            const term = $form.find("#materialPickFind").val().trim();
            $form.find("#materialPickFound").html(!term ? "" : found.filter(notChosen).map(other => offerRow(other, " · " + escapeHtml(other.category))).join("") || "<p class='small text-muted mb-1'>Nothing else found</p>");
        };
        const summary = function () {
            const wanted = quantityOf($quantity), others = chosenSum(), main = wanted - Math.min(others, shortNow());
            $form.find("#materialPickSummary").text(chosenOthers.length && wanted ? "Add books " + [main ? main + "× " + data.type.name : ""].concat(chosenOthers.map(other => (other.quantity || 0) + "× " + label(other))).filter(Boolean).join(" + ")
                + (others < shortNow() ? " (" + (shortNow() - others) + " still short)" : "") : "");
            $form.find("#materialPickNote").parent().toggleClass("d-none", !chosenOthers.length);
        };
        const listChosen = function () {
            $form.find("#materialPickChosen").html(!chosenOthers.length ? "" : "<div class='small font-weight-bold mt-1'>Chosen</div>" + chosenOthers.map(other => "<div class='materialPickRow materialPickChosenRow' data-key='" + keyOfStock(other) + "'><span>" + escapeHtml(other.name) + badge(other) + " <span class='small materialPickFreeThere " + (other.quantity > other.free ? "text-danger" : "text-muted") + "'>" + other.free + " free</span></span>"
                + "<input class='form-control form-control-sm' inputmode='numeric' value='" + (other.quantity || "") + "' aria-label='Quantity of " + attribute(label(other)) + "'>"
                + "<button type='button' class='btn btn-sm btn-link text-danger materialPickDrop' aria-label='Take out " + attribute(label(other)) + "'>&times;</button></div>").join(""));
        };

        if (!isPackage && data.caseContents && data.caseContents.length) $form.find("#materialPickCase").html("<h6 class='font-weight-bold mb-1'>Contents</h6><ul class='list-unstyled small mb-2'></ul>");
        const showCase = wanted => $form.find("#materialPickCase ul").html((data.caseContents || []).map(content => "<li>" + content.quantity * wanted + "× " + escapeHtml(content.name) + "</li>").join(""));
        if (!isPackage && data.references.length) $form.find("#materialPickReferences").html("<h6 class='font-weight-bold mb-1'>Reference items</h6>" + rows(data.references, null, 0));

        const update = function () {
            const wanted = quantityOf($quantity);
            $quantity.toggleClass("is-invalid", !wanted);
            if (isPackage) {
                $form.find("#materialPickContents").html(data.contents.map(function (content) {
                    const count = content.quantity * wanted;
                    return "<div class='materialPickRow'><span>" + count + "× " + escapeHtml(content.name)
                        + (content.references.length ? "<small class='d-block text-muted'>with " + content.references.map(r => (r.quantity * count) + "× " + escapeHtml(r.name)).join(", ") + "</small>" : "")
                        + content.withUnits.map(group => "<small class='d-block text-muted'>with " + escapeHtml(group.tags.join(", ")) + (group.more ? " and " + group.more + " more" : "") + " also " + group.items.map(escapeHtml).join(", ") + "</small>").join("")
                        + "</span><span class='small text-nowrap'>" + freeText(content.free, count - content.free) + "</span></div>";
                }).join("") || "<p class='text-muted'>Nothing is in this package.</p>");
                return;
            }
            const short = Math.max(0, wanted - data.free);
            showCase(wanted);
            $form.find("#materialPickStock").html("<b class='" + (short ? "text-danger" : "text-success") + "'>" + data.free + " of " + data.owned + " free</b> for the job's dates"
                + (data.held ? " · " + data.held + " of them reserved by other jobs" : "") + (short ? " · <b class='text-danger'>" + short + " short</b>" : ""));
            $form.find("#materialPickChart").html(chart(data.days, wanted));
            /* The same type can be wanted more than once, so what is free is used up row by row */
            const used = {[data.type.id]: wanted};
            nodes.forEach(function (node) {
                const $row = $form.find(".materialPickRow[data-index='" + node.index + "']"), $input = $row.find("input.form-control");
                node.disabled = !!node.parent && (node.parent.disabled || !node.parent.checked);
                const base = node.parent ? node.parent.quantity : wanted;
                if (!node.edited) $input.val(node.item.quantity * base || "");
                node.quantity = quantityOf($input);
                const on = node.checked && !node.disabled;
                $row.find(":checkbox").prop("disabled", node.disabled);
                $input.prop("disabled", !on).toggleClass("is-invalid", on && !node.quantity && wanted > 0);
                if (on) used[node.item.id] = (used[node.item.id] || 0) + node.quantity;
                $row.find(".materialPickFree").html(freeText(node.item.free, on ? Math.min(node.quantity, used[node.item.id] - node.item.free) : 0));
            });
            offers();
            summary();
        };
        $form.on("input", "#materialPickQuantity", update);
        $form.on("input", "#materialPickReferences input.form-control", function () { nodes[$(this).closest(".materialPickRow").data("index")].edited = true; update(); });
        $form.on("change", "#materialPickReferences :checkbox", function () { nodes[$(this).closest(".materialPickRow").data("index")].checked = this.checked; update(); });
        $form.on("click", ".materialPickAlternative", function () {
            const key = String($(this).closest(".materialPickRow").data("key")), other = data.alternatives.concat(found).find(other => keyOfStock(other) === key);
            const missing = Math.max(1, shortNow() - chosenSum());
            chosenOthers.push(Object.assign({}, other, {quantity: other.free > 0 ? Math.min(missing, other.free) : missing}));
            listChosen();
            update();
        });
        $form.on("click", ".materialPickDrop", function () {
            const key = String($(this).closest(".materialPickRow").data("key"));
            chosenOthers.splice(chosenOthers.findIndex(other => keyOfStock(other) === key), 1);
            listChosen();
            update();
        });
        $form.on("input", ".materialPickChosenRow input", function () {
            const $row = $(this).closest(".materialPickRow"), other = chosenOthers.find(other => keyOfStock(other) === String($row.data("key")));
            other.quantity = quantityOf($(this));
            $(this).toggleClass("is-invalid", !other.quantity);
            $row.find(".materialPickFreeThere").toggleClass("text-danger", other.quantity > other.free).toggleClass("text-muted", other.quantity <= other.free);
            summary();
        });
        /* The same search as for adding material, so free is what is free for the job's dates; in every business */
        const find = function () {
            const term = $form.find("#materialPickFind").val().trim(), current = ++findNumber;
            if (!term) { found = []; offers(); return; }
            $.post(options.api + "search.php", {projects_id: options.project, term: term, all: 1}, function (answer) {
                if (current !== findNumber || !answer.result) return;
                found = answer.response.types.filter(type => type.id !== data.type.id || type.stockInstance !== data.stockInstance);
                if (!options.severalBusinesses) found.forEach(type => { type.business = null; }); // Only one business to book from
                offers();
            });
        };
        $form.on("input", "#materialPickFind", function () { clearTimeout(findTimer); findTimer = setTimeout(find, 200); });
        $form.on("keydown", "#materialPickFind", function (event) { if (event.key === "Enter") { event.preventDefault(); clearTimeout(findTimer); find(); } });

        const submit = function () {
            const wanted = quantityOf($quantity);
            if (!wanted || wanted > 10000) { $quantity.addClass("is-invalid").trigger("focus"); return false; }
            const values = {projectsSections_id: $form.find("#materialPickSection").val() || ""};
            if (isPackage) {
                values.packages_id = data.package.id;
                values.quantity = wanted;
            } else {
                values.stockInstance = stockInstance || "";
                // The alternatives take the place of what is short; what is chosen beyond that is booked as well
                const instead = Math.min(chosenSum(), Math.max(0, wanted - data.free));
                values.assetTypes_id = data.type.id;
                values.quantity = wanted - instead;
                let invalid = false;
                /* With some booked as something else, fewer reference items are needed for this type */
                const scaled = node => !instead ? node.quantity : (node.edited ? Math.max(1, Math.round(node.quantity * values.quantity / wanted)) : node.item.quantity * (node.parent ? scaled(node.parent) : values.quantity));
                const chosen = parent => nodes.filter(node => node.parent === parent && node.checked).map(function (node) {
                    if (!node.quantity) invalid = true;
                    return {id: node.item.id, quantity: scaled(node), items: chosen(node)};
                });
                values.references = JSON.stringify(values.quantity ? chosen(null) : []);
                if (invalid) { $form.find(".is-invalid").first().trigger("focus"); return false; }
                if (chosenOthers.length) {
                    if (chosenOthers.some(other => !other.quantity)) { $form.find(".materialPickChosenRow .is-invalid").first().trigger("focus"); return false; }
                    values.alternatives = JSON.stringify(chosenOthers.map(other => ({id: other.id, quantity: other.quantity, stockInstance: other.stockInstance})));
                    values.alternativeNote = $form.find("#materialPickNote").is(":checked") ? 1 : 0;
                }
            }
            options.add(values, function (response) {
                box.one("hidden.bs.modal", () => options.added(response));
                close(box);
            });
            return false;
        };
        $form.on("submit", event => { event.preventDefault(); submit(); });
        update();
        const box = bootbox.dialog({
            title: escapeHtml(subject.name) + (isPackage ? " <small class='text-muted'>package</small>" : " <small class='text-muted'>" + escapeHtml(subject.category) + "</small>")
                + (options.otherBusiness ? " <span class='badge badge-info'>" + escapeHtml(options.otherBusiness) + "</span>" : ""),
            message: $form, onEscape: true, scrollable: true,
            buttons: {cancel: {label: "Cancel", className: "btn-default"}, add: {label: "Add", className: "btn-primary", callback: () => submit()}}
        });
        box.on("shown.bs.modal", () => $quantity.trigger("focus").trigger("select"));
        box.on("hidden.bs.modal", () => { if (options.closed) options.closed(); });
    }

    return {dialog: dialog, askCame: askCame, shortNote: shortNote, assetNote: assetNote};
})();
