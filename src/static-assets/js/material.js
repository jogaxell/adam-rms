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
        // What was typed into a field just before is saved first
        whenSaved(function () {
            let saved = false;
            ajaxcall("projects/material/" + endpoint + ".php", Object.assign({projects_id: project}, data), function (result) {
                saved = true;
                finished();
                otherTabsOutdated = true;
                if (done) done(result.response); else reload(shortNote(result.response));
            }, false);
            $(document).one("ajaxComplete", () => { if (!saved) finished(); });
        });
    }

    function shortNote(response) {
        // Already escaped by the server
        if ((response.kept || []).length) return {type: "warning", title: "Saved. " + response.kept.join(", ") + " stays on the job, as it is packed, out or missing"};
        const short = (response.short || []).reduce((sum, line) => sum + line.short, 0);
        if (!short && response.othersShort) return {type: "warning", title: "Saved. Other jobs are " + response.othersShort + " short now"};
        return short ? {type: "warning", title: "Saved, but " + short + " short"} : {type: "success", title: "Saved"};
    }

    /* The list is replaced as a whole. What the person is doing on it stays: focus and what is typed there, ticks, open
       lines and the search. It waits while the mouse is down, so a click isn't lost with the button under it */
    let reloads = 0, mouseDown = false, replacing = false;
    $(document).on("mousedown", () => { mouseDown = true; }).on("mouseup dragend contextmenu", () => { mouseDown = false; });

    function reload(note, then) {
        const current = ++reloads;
        $.get(location.pathname, {id: project, part: "material"}, function put(html) {
            if (current !== reloads) { if (note) toast.fire(note); if (then) then(); return; } // A newer list is on its way
            if (mouseDown || $("#material .dropdown-menu.show:not(#materialAddResults)").length) return void setTimeout(() => put(html), 100);
            const ids = (selector, key) => $(selector).map(function () { return $(this).closest("tr").data(key); }).get();
            const open = ids(".materialToggle[aria-expanded=true]", "line"), checked = ids(".materialLineCheck:checked", "line"), checkedUnits = ids(".materialUnitCheck:checked", "unit");
            const $search = $("#materialAddSearch"), searching = $search.is(":focus"), term = $search.val(), addTo = $("#materialAddTo").val(), fromBusiness = $("#materialStockFrom").val();
            const scroll = $(window).scrollTop(), listScroll = $(".materialScroll").scrollTop(), line = $(".materialLine.is-current").data("line");
            const panel = $(".jobAttentionPanel:not(.d-none)").attr("id");
            const typed = $(".materialField").filter(function () { return differs($(this)); }).map(function () { return {key: keyOf($(this)), value: $(this).val()}; }).get();
            const focused = document.activeElement && $(document.activeElement).is(".materialField")
                ? {key: keyOf($(document.activeElement)), from: document.activeElement.selectionStart, to: document.activeElement.selectionEnd} : null;
            replacing = true; // Taking the focused field away mustn't save what is half typed
            $("#material").replaceWith(html);
            replacing = false;
            if (panel) $(".jobChip[aria-controls='" + panel + "']").trigger("click");
            open.forEach(id => showUnits($("#materialLine" + id), true));
            checked.forEach(id => $("#materialLine" + id + " .materialLineCheck").prop("checked", true));
            checkedUnits.forEach(id => $(".materialUnit[data-unit='" + id + "'] .materialUnitCheck").prop("checked", true));
            if (addTo) $("#materialAddTo").val(addTo);
            if (fromBusiness) $("#materialStockFrom").val(fromBusiness);
            if (term) { $("#materialAddSearch").val(term); if (searching) search(); }
            if (searching) $("#materialAddSearch").trigger("focus");
            typed.forEach(field => { const $field = fieldOf(field.key); if ($field.length) $field.val(field.value).toggleClass("is-changed", differs($field)); });
            show();
            $("#materialLine" + line).addClass("is-current");
            if (focused) {
                const field = fieldOf(focused.key)[0];
                if (field) { field.focus({preventScroll: true}); field.setSelectionRange(focused.from, focused.to); }
            }
            $(".materialScroll").scrollTop(listScroll);
            $(window).scrollTop(scroll);
            showTicks();
            if (note) toast.fire(note);
            if (then) then();
        }).fail(() => location.reload());
    }

    /* Bootstrap ignores hiding a dialog that is still opening, so then it's hidden once it is open */
    function close(dialog) {
        dialog.one("shown.bs.modal", () => dialog.modal("hide"));
        dialog.modal("hide");
    }

    /* ---- Fields typed into the list: each saves on its own ---- */

    const formats = {quantity: /^\d{1,5}([.,]\d{1,2})?$/, customPrice: /^(-?\d{1,9}([.,]\d{1,4})?)?$/, discount: /^(\d{1,3}([.,]\d{1,2})?)?$/, name: /\S/, comment: /^/};
    const number = value => parseFloat(String(value).replace(",", "."));
    // Text is also saved while it is typed, after a pause. A number only once it is finished: "1" on the way to "15" would let assets go
    const whileTyping = ["comment", "name"], PAUSE = 1000, TICK = 2500;
    const timers = {}, ticks = {}, queue = [], waiting = [];
    let saving = false;

    const keyOf = $field => $field.closest("tr").data("line") + ":" + $field.data("field");
    const fieldOf = key => $("#materialLine" + key.split(":")[0] + " .materialField[data-field='" + key.split(":")[1] + "']");
    const differs = $field => String($field.val()) !== ($field.attr("data-original") || "");
    /* Typed, and neither saved nor being saved */
    const unsent = $field => { const value = String($field.val()).trim(); return value !== ($field.attr("data-original") || "").trim() && value !== $field.attr("data-sent"); };

    function isValid($field) {
        const name = $field.data("field"), value = String($field.val()).trim();
        if (!formats[name].test(value)) return false;
        if (name === "quantity") return number(value) > 0 && ($field.closest("tr").data("kind") === "text" || Number.isInteger(number(value)));
        return name !== "discount" || value === "" || number(value) <= 100;
    }

    function revert($field) {
        $field.val($field.attr("data-original") || "").removeAttr("data-sent").removeClass("is-changed").addClass("is-invalid");
    }

    /* Sends these fields in one request, if they changed */
    function commit($fields) {
        const changes = [];
        $fields.each(function () {
            const $field = $(this), key = keyOf($field);
            clearTimeout(timers[key]);
            if (!unsent($field)) return;
            if (!isValid($field)) {
                revert($field);
                toast.fire({type: "error", title: "Not saved: whole numbers for assets, prices like 12.50, discounts from 0 to 100, and a line needs a text"});
                return;
            }
            const value = String($field.val()).trim();
            $field.attr("data-sent", value).addClass("is-changed");
            changes.push({id: $field.closest("tr").data("line"), field: $field.data("field"), value: value, key: key});
        });
        if (!changes.length) return;
        queue.push(changes);
        sendNext();
    }

    let note = null;
    function sendNext() {
        if (saving || !queue.length) return;
        saving = true;
        const changes = queue.shift(), lines = {};
        changes.forEach(change => { (lines[change.id] = lines[change.id] || {id: change.id})[change.field] = change.value; });
        const failed = function (message) {
            changes.forEach(change => { const $field = fieldOf(change.key); if ($field.attr("data-sent") === change.value) revert($field); });
            toast.fire({type: "error", title: "Not saved. " + (message || "Please check your connection"), timer: 8000});
        };
        $.ajax({url: $("#material").data("api") + "edit.php", type: "POST", data: {projects_id: project, changes: JSON.stringify(Object.values(lines))}, dataType: "json"})
            .done(function (answer) {
                if (!answer.result) return failed(answer.error && answer.error.message); // Escaped by the server
                otherTabsOutdated = true;
                changes.forEach(function (change) {
                    const $field = fieldOf(change.key);
                    $field.attr("data-original", change.value);
                    if ($field.attr("data-sent") === change.value) $field.removeAttr("data-sent");
                    $field.toggleClass("is-changed", unsent($field));
                    ticks[change.key] = Date.now();
                });
                note = shortNote(answer.response);
            })
            .fail(() => failed())
            .always(function () {
                saving = false;
                if (queue.length) return sendNext();
                // The list again, for the prices and counts the change moved; only a warning needs saying, the tick says "saved"
                const warning = note && note.type === "warning" ? note : null;
                if (note) reload(warning);
                note = null;
                waiting.splice(0).forEach(run => run());
            });
    }

    function whenSaved(run) {
        if (!saving && !queue.length) return run();
        waiting.push(run);
    }

    function showTicks() {
        Object.keys(ticks).forEach(function (key) {
            const age = Date.now() - ticks[key], field = fieldOf(key)[0];
            if (age >= TICK) return delete ticks[key];
            if (!field) return;
            $(field).siblings(".materialTick").remove();
            $("<span class='materialTick' role='status' title='Saved' aria-label='Saved'>&#10003;</span>")
                .css({left: field.offsetLeft + field.offsetWidth - 18, top: field.offsetTop + (field.offsetHeight - 16) / 2, animationDelay: "-" + age + "ms"})
                .insertAfter(field).on("animationend", function () { $(this).remove(); });
        });
    }

    $(document).on("input", ".materialField", function () {
        const $field = $(this).removeClass("is-invalid"), key = keyOf($field);
        $field.toggleClass("is-changed", differs($field)).siblings(".materialTick").remove();
        clearTimeout(timers[key]);
        if (whileTyping.includes($field.data("field"))) timers[key] = setTimeout(function () {
            const $now = fieldOf(key);
            if ($now.length && isValid($now)) commit($now); // An emptied text waits until the field is left
        }, PAUSE);
    });
    $(document).on("change focusout", ".materialField", function () { if (!replacing) commit($(this)); });
    $(document).on("keydown", ".materialField", function (event) {
        if (event.key === "Enter") { event.preventDefault(); commit($(this)); }
        if (event.key === "Escape") { clearTimeout(timers[keyOf($(this))]); $(this).val($(this).attr("data-sent") ?? ($(this).attr("data-original") || "")).removeClass("is-changed is-invalid"); }
    });
    // Only while something isn't saved yet
    $(window).on("beforeunload", () => saving || queue.length || $(".materialField").filter(function () { return unsent($(this)); }).length ? "Your last change is still being saved" : undefined);

    /* ---- Adding material ---- */

    let searchTimer, searchNumber = 0, results = [];

    /* The business whose stock is searched and booked; empty (the job's own) where there is no choice */
    const stockFrom = () => $("#materialStockFrom").val() || "";
    $(document).on("change", "#materialStockFrom", function () { closeResults(); if ($("#materialAddSearch").val().trim()) search(); $("#materialAddSearch").trigger("focus"); });

    function closeResults() {
        results = [];
        $("#materialAddResults").removeClass("show").empty();
        $("#materialAddSearch").attr("aria-expanded", "false").removeAttr("aria-activedescendant");
    }

    function search(then) {
        const term = $("#materialAddSearch").val().trim(), current = ++searchNumber;
        if (!term) { closeResults(); return; }
        $.post($("#material").data("api") + "search.php", {projects_id: project, term: term, stockInstance: stockFrom()}, function (answer) {
            if (current !== searchNumber) return;
            if (!answer.result) { closeResults(); return; }
            const packages = (answer.response.packages || []).map(item => ({package: item}));
            const grouped = [];
            (answer.response.categories || []).forEach(category => category.types.forEach((type, i) => grouped.push({type: type, heading: i ? null : category})));
            results = (answer.response.asset ? [{asset: answer.response.asset}] : []).concat(packages.filter(entry => entry.package.exact), grouped, answer.response.types.map(type => ({type: type})), packages.filter(entry => !entry.package.exact));
            $("#materialAddResults").html(results.map(function (entry, index) {
                let name, side;
                /* A category the term names: a heading, then all its types. The next heading, or a line, ends it */
                const heading = entry.heading ? "<h6 class='dropdown-header materialAddCategory'>Category: " + escapeHtml(entry.heading.name) + (entry.heading.group && entry.heading.group !== entry.heading.name ? " <span class='font-weight-normal'>" + escapeHtml(entry.heading.group) + "</span>" : "") + "</h6>" : "";
                const after = grouped.length && index && grouped.includes(results[index - 1]) && !grouped.includes(entry) ? "<div class='dropdown-divider'></div>" : "";
                if (entry.package) {
                    name = "<i class='fas fa-box-open text-muted mr-1'></i><b>" + escapeHtml(entry.package.name) + "</b> <span class='text-muted'>package</span>";
                    side = "<span class='text-muted'>" + entry.package.types + (entry.package.types == 1 ? " type" : " types") + "</span>";
                } else if (entry.asset) {
                    name = "<b>" + escapeHtml(entry.asset.tag) + "</b> " + escapeHtml(entry.asset.name);
                    side = entry.asset.reason ? "<span class='text-danger'>" + escapeHtml(entry.asset.reason) + "</span>" : "<span class='text-success'>this asset</span>";
                } else {
                    const type = entry.type, enough = type.free > 0;
                    name = "<b>" + escapeHtml(type.name) + "</b> <span class='text-muted'>" + (grouped.includes(entry) ? "" : escapeHtml(type.category)) + "</span>";
                    side = "<span class='" + (enough ? "text-success" : "text-danger") + "'>" + type.free + " of " + type.owned + " free</span>" + (type.held ? " <span class='text-muted'>(" + type.held + " reserved)</span>" : "");
                }
                return after + heading + "<button type='button' class='dropdown-item d-flex justify-content-between' role='option' id='materialAddResult" + index + "' data-index='" + index + "'><span>" + name + "</span><span class='ml-3 text-nowrap small'>" + side + "</span></button>";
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

    /* A scanned or typed tag is that very asset, and a scanned package code that package: they are added at once.
       Anything picked by name opens the dialog first, which says what is free and what comes with it */
    function add(entry, entered, inCase) {
        if (!entry) return;
        closeResults();
        // An asset picked from the list, not scanned or typed: say first what comes along with it
        if (entry.asset && !entered) {
            const data = {assets_id: [entry.asset.id], projectsSections_id: $("#materialAddTo").val() || ""};
            post("add", Object.assign({preview: 1}, data), function (preview) {
                // Whoever answered "In case ..." has said what gets booked
                if (preview.inCase || !(preview.came || []).length) { add(entry, true, preview.inCase); return; }
                bootbox.confirm({title: "Add " + escapeHtml(entry.asset.tag) + " " + escapeHtml(entry.asset.name), message: "<p class='mb-1'>Also booked with it:</p><ul class='mb-0' id='materialComesWith'>" + preview.came.map(item => "<li>" + item + "</li>").join("") + "</ul>",
                    onEscape: true, buttons: {confirm: {label: "Add", className: "btn-primary"}, cancel: {label: "Cancel", className: "btn-default"}},
                    callback: yes => { if (yes) add(entry, true); else $("#materialAddSearch").trigger("focus"); }});
            });
            return;
        }
        if (entry.asset || (entered && entry.package && entry.package.exact == 1)) {
            const data = {projectsSections_id: $("#materialAddTo").val() || ""};
            if (inCase) data.inCase = inCase;
            if (entry.asset) data.assets_id = [entry.asset.id];
            else { data.packages_id = entry.package.id; data.quantity = 1; }
            post("add", data, function (response) {
                $("#materialAddSearch").val("").trigger("focus");
                const note = shortNote(response);
                // Already escaped by the server
                if (entry.asset && (response.came || []).length) note.title += ". With it: " + response.came.join(", ");
                reload(note);
            });
            return;
        }
        pick(entry.package ? {packages_id: entry.package.id} : {assetTypes_id: entry.type.id, stockInstance: stockFrom()});
    }

    let picking = false;
    function pick(what) {
        if (picking) return;
        picking = true;
        whenSaved(function () {
            $(document).one("ajaxComplete", () => { picking = false; });
            ajaxcall("projects/material/pick.php", Object.assign({projects_id: project}, what), result => pickDialog(result.response, what.stockInstance), false);
        });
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

    function pickDialog(data, stockInstance) {
        const isPackage = !!data.package, subject = isPackage ? data.package : data.type;
        const $sections = $("#materialAddTo");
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
        const $quantity = $form.find("#materialPickQuantity");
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
            $.post($("#material").data("api") + "search.php", {projects_id: project, term: term, all: 1}, function (answer) {
                if (current !== findNumber || !answer.result) return;
                found = answer.response.types.filter(type => type.id !== data.type.id || type.stockInstance !== data.stockInstance);
                if (!$("#materialStockFrom").length) found.forEach(type => { type.business = null; }); // Only one business to book from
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
            post("add", values, function (response) {
                dialog.one("hidden.bs.modal", function () {
                    $("#materialAddSearch").val("").trigger("focus");
                    reload(shortNote(response));
                });
                close(dialog);
            });
            return false;
        };
        $form.on("submit", event => { event.preventDefault(); submit(); });
        update();
        const $from = $("#materialStockFrom option[value='" + stockInstance + "']");
        const otherBusiness = stockInstance && $from.index() > 0 ? $from.text() : ""; // The job's own business comes first
        const dialog = bootbox.dialog({
            title: escapeHtml(subject.name) + (isPackage ? " <small class='text-muted'>package</small>" : " <small class='text-muted'>" + escapeHtml(subject.category) + "</small>")
                + (otherBusiness ? " <span class='badge badge-info'>" + escapeHtml(otherBusiness) + "</span>" : ""),
            message: $form, onEscape: true, scrollable: true,
            buttons: {cancel: {label: "Cancel", className: "btn-default"}, add: {label: "Add", className: "btn-primary", callback: () => submit()}}
        });
        dialog.on("shown.bs.modal", () => $quantity.trigger("focus").trigger("select"));
        dialog.on("hidden.bs.modal", () => $("#materialAddSearch").trigger("focus"));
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
            if (active !== undefined && $(this).data("searched") === $(this).val()) add(results[active], true);
            else search(() => { if (results[0] && (results[0].asset || (results[0].package && results[0].package.exact == 1))) add(results[0], true); });
        }
    });
    $(document).on("click", "#materialAddResults .dropdown-item", function () { add(results[$(this).data("index")]); });
    $(document).on("click", event => { if (!$(event.target).closest(".materialAdd").length) closeResults(); });

    /* ---- Free text and sections ---- */

    function addText(section) {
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
        const dialog = bootbox.dialog({title: "Add free text", message: $form, onEscape: true, buttons: {cancel: {label: "Cancel", className: "btn-default"}, ok: {label: "Add", className: "btn-primary", callback: submit}}});
        dialog.on("shown.bs.modal", () => $form.find("[name=name]").trigger("focus"));
        // Enter in any field adds the line (Shift+Enter is a new line where the text can have one)
        $form.on("keydown", "input, textarea", function (event) {
            if (event.key !== "Enter" || event.originalEvent.isComposing || (event.shiftKey && this.tagName === "TEXTAREA")) return;
            event.preventDefault();
            submit();
        });
        $form.on("submit", event => { event.preventDefault(); submit(); });
    }
    $(document).on("click", "#materialAddText", () => addText($("#materialAddTo").val()));
    $(document).on("click", ".materialSectionText", function () { addText($(this).closest("tbody").data("section")); });

    function nameSection(title, value, id) {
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
        const order = $(".materialSection[data-section!='']").map(function () { return $(this).data("section"); }).get();
        const from = order.indexOf($(this).closest("tbody").data("section")), to = from + $(this).data("move");
        if (to < 0 || to >= order.length) return;
        order.splice(to, 0, order.splice(from, 1)[0]);
        post("sortSections", {order: order});
    });
    $(document).on("click", ".materialSectionDelete", function () {
        const $section = $(this).closest("tbody");
        bootbox.confirm("Remove the section \"" + escapeHtml($section.find(".materialSectionName").text()) + "\"? What is in it stays on the job.", yes => { if (yes) post("deleteSection", {projectsSections_id: $section.data("section")}); });
    });

    /* ---- Selected lines and assets ---- */

    const lines = () => $(".materialLineCheck:checked").map(function () { return $(this).closest("tr").data("line"); }).get();
    const units = () => $(".materialUnitCheck:checked").map(function () { return $(this).closest("tr").data("unit"); }).get();

    /* The toolbar's actions are always there; each says why it can't be used */
    function showSelection() {
        const lineCount = lines().length, unitCount = units().length;
        $("#materialSelectionCount").text([lineCount ? lineCount + " line" + (lineCount === 1 ? "" : "s") : "", unitCount ? unitCount + " asset" + (unitCount === 1 ? "" : "s") : ""].filter(Boolean).join(", "));
        const set = (selector, reason) => $(selector).each(function () { $(this).prop("disabled", !!reason).attr("title", reason || $(this).data("on-title")); });
        const needLines = lineCount ? "" : "Select lines first";
        set(".materialFill, #materialRemove", needLines);
        set("#materialMove", needLines || ($(".materialSection[data-section!='']").length ? "" : "Add a section first"));
        set("#materialStatus", unitCount ? "" : (lineCount ? "No assets are chosen for these lines yet" : "Select lines first"));
        set("#materialRelease", unitCount ? "" : (lineCount ? "No assets are chosen for these lines yet" : "Select lines first"));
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
            let $fields = $();
            ids.forEach(id => { $fields = $fields.add($("#materialLine" + id + " .materialField[data-field='" + $button.data("field") + "']").val(value)); });
            commit($fields);
        }});
    });
    $(document).on("click", "#materialMove", function () {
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
        const ids = lines();
        bootbox.confirm({message: "Remove " + (ids.length === 1 ? "this line" : "these " + ids.length + " lines") + " and what comes with " + (ids.length === 1 ? "it" : "them") + "?", buttons: {confirm: {label: "Remove", className: "btn-danger"}, cancel: {label: "Cancel", className: "btn-default"}},
            callback: yes => { if (yes) post("remove", {projectsLines_id: ids}); }});
    });
    $(document).on("click", "#materialRelease", function () { post("releaseUnits", {assetsAssignments_id: units()}); });
    $(document).on("click", "#materialStatus", function () {
        const ids = units();
        if (!ids.length) return;
        bootbox.prompt({title: "Status of " + ids.length + " asset" + (ids.length === 1 ? "" : "s"), inputType: "select", inputOptions: JSON.parse($("#materialStatuses").text()), callback: function (status) {
            if (status) whenSaved(() => ajaxcall("projects/assets/setStatus.php", {assetsAssignments_id: ids, assetsAssignments_status: status, withContents: 1}, function () { otherTabsOutdated = true; reload({type: "success", title: "Saved"}); }));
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
        whenSaved(() => ajaxcall("projects/material/units.php", {projects_id: project, projectsLines_id: line}, result => show(result.response), false));
    }
    const unitLabel = unit => "<b>" + escapeHtml(unit.tag) + "</b>" + (unit.storage ? " <span class='text-muted small'>" + escapeHtml(unit.storage) + "</span>" : "") + (unit.notes ? " <span class='text-muted small'>" + escapeHtml(unit.notes) + "</span>" : "") + (unit.reason ? " <span class='text-danger small'>" + escapeHtml(unit.reason) + "</span>" : "");

    /* Every asset of the line's type, with why one can't be used. With $swap, the unit's row, one other is picked to take its place */
    function unitDialog(line, $swap) {
        loadUnits(line, function (data) {
            const swapping = $swap ? String($swap.data("unit")) : null;
            const $list = $("<div><div class='form-inline mb-2'><input class='form-control form-control-sm mr-3' id='materialUnitFind' placeholder='Type or scan a tag' aria-label='Find a tag'><span id='materialUnitCount'></span></div><div class='materialUnitsDialog'></div></div>");
            $list.find(".materialUnitsDialog").html(data.units.map(unit => "<div class='custom-control " + (swapping ? "custom-radio" : "custom-checkbox") + " materialUnitOption'><input type='" + (swapping ? "radio' name='materialUnitSwap" : "checkbox") + "' class='custom-control-input' id='materialUnit" + unit.assets_id + "' value='" + unit.assets_id + "' data-tag='" + escapeHtml(unit.tag).toLowerCase().replace(/'/g, "&#39;") + "' data-chosen='" + (unit.assetsAssignments_id || "") + "'"
                + (unit.assetsAssignments_id && !swapping ? " checked" : "") + (unit.reason || (swapping && unit.assetsAssignments_id) ? " disabled" : "") + "><label class='custom-control-label' for='materialUnit" + unit.assets_id + "'>" + unitLabel(unit)
                + (swapping && unit.assetsAssignments_id ? " <span class='text-muted small'>" + (String(unit.assetsAssignments_id) === swapping ? "to be replaced" : "already chosen") + "</span>" : "") + "</label></div>").join(""));
            const count = function () {
                if (swapping) {
                    const free = $list.find(":radio:enabled").length;
                    $list.find("#materialUnitCount").text(free ? free + " free to take instead" : "No other asset of this type is free");
                    return true;
                }
                const chosen = $list.find(":checkbox:checked").length;
                $list.find("#materialUnitCount").text(chosen + " of " + data.quantity + " chosen").toggleClass("text-danger", chosen > data.quantity);
                return chosen <= data.quantity;
            };
            count();
            $list.on("change", ":checkbox, :radio", count);
            $list.on("input", "#materialUnitFind", function () {
                const text = this.value.trim().toLowerCase();
                $list.find(".materialUnitOption").each(function () { $(this).toggle($(this).text().toLowerCase().includes(text)); });
            });
            $list.on("keydown", "#materialUnitFind", function (event) {
                if (event.key !== "Enter") return;
                event.preventDefault();
                const $match = $list.find(".materialUnitOption :input:enabled").filter((i, box) => $(box).data("tag").toString() === this.value.trim().toLowerCase());
                if ($match.length) { $match.prop("checked", true).trigger("change"); $(this).val("").trigger("input"); }
                else toast.fire({type: "error", title: "This tag can't be chosen here"});
            });
            const dialog = bootbox.dialog({title: swapping ? "Take another one instead" : "Choose assets", message: $list, onEscape: true, buttons: {cancel: {label: "Cancel", className: "btn-default"}, ok: {label: swapping ? "Swap" : "Save", className: "btn-primary", callback: function () {
                if (swapping) {
                    const asset = $list.find(":radio:checked").val();
                    if (!asset) { toast.fire({type: "info", title: "Choose the asset to take instead"}); return false; }
                    post("swapUnit", {assetsAssignments_id: swapping, assets_id: asset}, response => { close(dialog); reload(shortNote(response)); });
                    return false;
                }
                if (!count()) return false;
                const release = $list.find(":checkbox:not(:checked)").filter((i, box) => $(box).data("chosen")).map((i, box) => $(box).data("chosen")).get();
                const choose = $list.find(":checkbox:checked").filter((i, box) => !$(box).data("chosen")).map((i, box) => box.value).get();
                if (!release.length && !choose.length) return true;
                post("setUnits", {projectsLines_id: line, release: release, choose: choose}, response => { close(dialog); reload(shortNote(response)); });
                return false;
            }}}});
            dialog.on("shown.bs.modal", () => $list.find("#materialUnitFind").trigger("focus"));
        });
    }
    $(document).on("click", ".materialChoose", function () { unitDialog($(this).closest("tr").data("line"), null); });
    $(document).on("click", ".materialSwap", function () {
        const $unit = $(this).closest("tr");
        unitDialog($unit.data("line"), $unit);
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
            + (costs ? field("cost", "Cost of the whole sub-hire", input("cost", "text", data.cost, "inputmode='decimal' placeholder='0.00'")) : "") + "</div>"
            + "<div class='form-row'>" + field("return", "Due back <span class='text-muted font-weight-normal'>(optional)</span>", input("return", "datetime-local", data.return || "")) + "</div>"
            + "<div class='form-group mb-0'><label for='materialSubHirecomment'>Comment</label>" + input("comment", "text", data.comment, "maxlength='2000'") + "</div></form>");
        const submit = function () {
            if (!$form[0].reportValidity()) return false;
            const values = {projectsLines_id: line, projectsSubHires_id: row ? data.subhire : ""};
            $form.serializeArray().forEach(item => { values[item.name] = item.value; });
            post("subHire", values, response => { close(dialog); reload(shortNote(response)); });
            return false;
        };
        const dialog = bootbox.dialog({title: row ? "Change the sub-hire" : "Sub-hire from a supplier", message: $form, onEscape: true, buttons: {cancel: {label: "Cancel", className: "btn-default"}, ok: {label: "Save", className: "btn-primary", callback: submit}}});
        $form.on("submit", event => { event.preventDefault(); submit(); });
    }
    $(document).on("click", ".materialSubHire", function () {
        const $row = $(this).closest("tr");
        subHireDialog($row.data("line"), null, parseInt($(this).data("short"), 10) || 0, parseInt($(this).data("quantity"), 10) || 1);
    });
    $(document).on("click", ".materialSubHireEdit", function () {
        const $row = $(this).closest("tr");
        subHireDialog($row.data("line"), $row, 0, parseInt($row.data("quantity"), 10) || 1);
    });
    $(document).on("click", ".materialSubHireRemove", function () {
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
        categories();
        showSelection();
    }
    function categories() {
        $(".materialCategoryRow").each(function () {
            $(this).toggleClass("d-none", !$(this).nextUntil(".materialCategoryRow, .materialSectionRow", ".materialLine:not(.d-none):not(.notAttention)").length);
        });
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
    $(document).on("show.bs.tab", "#nav-bar a", function () { if ((otherTabsOutdated || saving) && this.hash !== "#assets-view") { location.hash = this.hash; whenSaved(() => location.reload()); } });

    /** After the list was put on the page */
    function show() {
        const place = store.get();
        if (place.tab === "materialTabTotal") $("#materialTabTotal").tab("show");
        (place.hidden || []).forEach(value => $(".materialFilter[value='" + value + "']").prop("checked", false));
        if ((place.hidden || []).length) applyFilter(false);
        applyAttention();
        showSelection();
        watchSize();
        fit();
    }
    $(document).on("input", "#materialAddSearch", function () { $(this).removeData("searched"); });

    /* ---- The counts that need attention, in the job's header ---- */

    const unitKinds = ["overdue", "blocked", "flagged", "inspection", "taken"];
    let attention = null;

    /** Shows only the lines the chosen chip counts */
    function applyAttention() {
        const $chip = $(".jobChip[data-attention='" + attention + "']");
        if (!$chip.length) attention = null;
        $(".jobChip[aria-pressed]").each(function () { $(this).toggleClass("active", $(this).data("attention") === attention).attr("aria-pressed", $(this).data("attention") === attention ? "true" : "false"); });
        $(".materialLine").each(function () {
            const $line = $(this), off = !!attention && !String($line.data("flags")).split(" ").includes(attention);
            $line.add(".materialUnit[data-line='" + $line.data("line") + "'], .materialSubHireRow[data-line='" + $line.data("line") + "']").toggleClass("notAttention", off);
            if (off) $(".materialUnit[data-line='" + $line.data("line") + "'] .materialUnitCheck").add($line.find(".materialLineCheck")).prop("checked", false);
            else if (unitKinds.includes(attention)) showUnits($line, true);
        });
        $(".materialSection").each(function () { $(this).toggleClass("notAttention", !!attention && !$(this).find(".materialLine:not(.notAttention)").length); });
        categories();
        const count = $(".materialLine:not(.notAttention)").length;
        $("#materialAttentionNotice").toggleClass("d-none", !attention).find("> span").text(attention ? "Showing " + count + " line" + (count === 1 ? "" : "s") + ": " + $chip.text().trim() : "");
        showSelection();
    }
    const showTab = hash => $("#nav-bar a[href='" + hash + "']").tab("show");
    $(document).on("click", ".jobChip", function () {
        const $chip = $(this), kind = $chip.data("attention");
        if ($chip.data("panel")) {
            const $panel = $("#jobPanel-" + kind), open = $panel.hasClass("d-none");
            $(".jobAttentionPanel").addClass("d-none");
            $(".jobChip[data-panel]").removeClass("active").attr("aria-expanded", "false");
            if (open) { $panel.removeClass("d-none"); $chip.addClass("active").attr("aria-expanded", "true"); }
            fit();
            return;
        }
        attention = attention === kind ? null : kind;
        if (attention) { showTab("#assets-view"); $("#materialTabList").tab("show"); }
        applyAttention();
        fit();
    });
    $(document).on("click", "#materialAttentionClear", () => { attention = null; applyAttention(); fit(); });
    $(document).on("click", ".jobTabLink", function (event) { event.preventDefault(); showTab($(this).data("tab")); });

    $(document).on("click", ".needsAttentionFound", function () {
        const assignment = $(this).closest("tr").data("assignment");
        whenSaved(() => ajaxcall("warehouse/missing.php", {"assignments[]": assignment, missing: 0}, () => location.reload()));
    });
    $(document).on("click", ".needsAttentionWriteOff", function () {
        const $button = $(this), assignment = $button.closest("tr").data("assignment");
        const charge = $button.data("charge") == 1 ? "<div class='custom-control custom-checkbox'><input type='checkbox' class='custom-control-input' id='writeOffCharge'><label class='custom-control-label' for='writeOffCharge'>Add a line charging its replacement value (" + escapeHtml($button.attr("data-value")) + ") to this job</label></div>" : "";
        bootbox.dialog({title: "Write off " + escapeHtml($button.attr("data-name")), message: "<p>It will be retired from today, so nobody can book it again. This can't be undone here.</p>" + charge,
            buttons: {cancel: {label: "Cancel", className: "btn-default"}, confirm: {label: "Write off", className: "btn-danger", callback: function () {
                ajaxcall("warehouse/writeOff.php", {"assignments[]": assignment, charge: $("#writeOffCharge").is(":checked") ? 1 : 0}, () => location.reload());
            }}}});
    });

    /* ---- The list scrolls inside the page, on screens big enough for it ---- */

    function fit() {
        const $list = $(".materialScroll");
        if (!$list.length) return;
        if (!window.matchMedia("(min-width: 768px) and (min-height: 500px)").matches) return void $list.css("max-height", "");
        if (!$list.is(":visible")) return;
        let height = window.innerHeight - ($list[0].getBoundingClientRect().top + window.scrollY) - 14;
        const footer = $(".main-footer").outerHeight() || 0;
        if (height - footer >= 450) height -= footer; // Room for the page's footer too, so the page itself doesn't scroll
        $list.css("max-height", Math.max(height, 260) + "px");
    }
    let sizes = null;
    function watchSize() {
        if (!window.ResizeObserver) return;
        if (sizes) sizes.disconnect();
        sizes = new ResizeObserver(() => fit());
        $(".jobHeader, .materialToolbar, .content-header").each(function () { sizes.observe(this); });
    }
    $(window).on("resize", fit);
    $(document).on("shown.bs.tab", "#nav-bar a, #materialTabList", fit);

    /* ---- Copy from another job ---- */

    /** Says after copying or importing what there isn't enough of */
    function reportShort(response, done) {
        const short = response.short || [];
        reload({type: short.length ? "warning" : "success", title: done}, function () {
            if (!short.length) return;
            bootbox.alert("<p>" + escapeHtml(done) + ". There isn't enough of:</p><ul class='mb-0 materialShortList'>"
                + short.map(line => "<li>" + line.short + "× " + escapeHtml($("#materialLine" + line.id + " .materialItem b").first().text()) + "</li>").join("") + "</ul>");
        });
    }

    $(document).on("click", "#materialCopy", function () {
        const $form = $("<div><div class='form-group'><label for='materialCopyJob'>Job</label><select class='form-control' id='materialCopyJob' data-picker='search' data-source='materialJob' data-picker-manual data-placeholder='Name, number or client'></select></div><div id='materialCopySections'></div></div>");
        const chosen = () => $form.find(".materialCopySection:checked").map(function () { return this.value; }).get();
        const dialog = bootbox.dialog({title: "Copy from job", message: $form, onEscape: true, buttons: {cancel: {label: "Cancel", className: "btn-default"}, ok: {label: "Copy", className: "btn-primary materialCopyGo", callback: function () {
            if (!chosen().length) return false;
            post("copySections", {from: $form.find("#materialCopyJob").val(), sections: chosen()}, response => {
                close(dialog);
                reportShort(response, "Copied " + response.copied + " line" + (response.copied === 1 ? "" : "s"));
            });
            return false;
        }}}});
        const $go = dialog.find(".materialCopyGo").prop("disabled", true);
        dialog.on("shown.bs.modal", function () {
            Pickers.init($form.find("#materialCopyJob"), {params: () => ({exclude: project})});
            $form.find("#materialCopyJob").select2("open");
        });
        $form.on("change", "#materialCopyJob", function () {
            $go.prop("disabled", true);
            ajaxcall("projects/material/jobSections.php", {projects_id: project, from: this.value}, function (answer) {
                const sections = answer.response.sections;
                $form.find("#materialCopySections").html("<p class='mb-1 font-weight-bold'>What to copy</p>" + sections.map(section =>
                    "<div class='custom-control custom-checkbox mb-1'><input type='checkbox' class='custom-control-input materialCopySection' id='materialCopySection" + section.id + "' value='" + section.id + "'" + (section.lines.length ? " checked" : "") + ">"
                    + "<label class='custom-control-label' for='materialCopySection" + section.id + "'>" + escapeHtml(section.name === null ? "No section" : section.name)
                    + " <span class='small text-muted'>" + escapeHtml(section.lines.join(", ") || "empty") + "</span></label></div>").join("")
                    + "<p class='small text-muted mt-2 mb-0'>Quantities, fixed prices, discounts and comments are copied, not which assets were chosen.</p>");
                $go.prop("disabled", !chosen().length);
            }, false);
        });
        $form.on("change", ".materialCopySection", () => $go.prop("disabled", !chosen().length));
    });

    /* ---- CSV import ---- */

    $(document).on("click", "#materialImport", function () {
        const $form = $("<div><div class='form-group'><label for='materialCsvFile'>CSV file</label><input type='file' class='form-control-file' id='materialCsvFile' accept='.csv,text/csv,text/plain'>"
            + "<small class='form-text text-muted'>The first row names the columns: Quantity, and Type ID or Type (its exact name). Section, Price each, Discount % and Comment are optional. The export has these columns.</small></div>"
            + "<div id='materialCsvPreview' aria-live='polite'></div></div>");
        let csv = null;
        const dialog = bootbox.dialog({title: "Import material", message: $form, size: "large", onEscape: true, scrollable: true, buttons: {cancel: {label: "Cancel", className: "btn-default"}, ok: {label: "Book", className: "btn-primary materialCsvGo", callback: function () {
            post("import", {csv: csv, mode: "book"}, response => {
                close(dialog);
                const booked = response.imported.booked;
                reportShort(response, "Booked " + booked + " row" + (booked === 1 ? "" : "s"));
            });
            return false;
        }}}});
        const $go = dialog.find(".materialCsvGo").prop("disabled", true);
        $form.on("change", "#materialCsvFile", function () {
            const file = this.files[0];
            $go.prop("disabled", true).text("Book");
            $form.find("#materialCsvPreview").empty();
            if (!file) return;
            if (file.size > 500000) return void $form.find("#materialCsvPreview").html("<p class='text-danger'>This file is bigger than 500 KB.</p>");
            file.arrayBuffer().then(function (bytes) {
                // Spreadsheets on Windows often save without UTF-8
                try { csv = new TextDecoder("utf-8", {fatal: true}).decode(bytes); } catch (e) { csv = new TextDecoder("windows-1252").decode(bytes); }
                ajaxcall("projects/material/import.php", {projects_id: project, csv: csv, mode: "preview"}, function (answer) {
                    const rows = answer.response.rows, good = rows.filter(row => !row.problem).length, bad = rows.length - good;
                    $form.find("#materialCsvPreview").html("<p><b>" + good + "</b> of " + rows.length + " rows can be booked" + (bad ? ", <b class='text-danger'>" + bad + " can't</b> and are left out" : "") + ".</p>"
                        + "<div class='table-responsive'><table class='table table-sm mb-0'><thead><tr><th>Row</th><th>Section</th><th>Item</th><th class='text-right'>Quantity</th><th>Result</th></tr></thead><tbody>"
                        + rows.map(row => "<tr class='" + (row.problem ? "materialCsvBad" : "") + "'><td>" + row.line + "</td><td>" + escapeHtml(row.section || "") + "</td><td>" + escapeHtml(row.name) + "</td><td class='text-right'>" + escapeHtml(row.quantity) + "</td><td>"
                            + (row.problem ? "<span class='text-danger'>" + escapeHtml(row.problem) + "</span>" : (row.kind === "text" ? "Free text" : "Matched"))
                            + (row.ignored.length ? " <span class='small text-muted'>(" + escapeHtml(row.ignored.join(", ")) + " not allowed for you)</span>" : "") + "</td></tr>").join("") + "</tbody></table></div>");
                    $go.prop("disabled", !good).text("Book " + good + " row" + (good === 1 ? "" : "s"));
                }, false);
            });
        });
    });

    /* ---- Keyboard ---- */

    $("body").popover({selector: "#materialShortcuts", trigger: "focus", html: true, sanitize: false, placement: "bottom", content: () => $("#materialShortcutList").html()});

    function moveCurrent(step) {
        const $lines = $(".materialLine:visible");
        if (!$lines.length) return false;
        const index = $lines.index($lines.filter(".is-current"));
        const next = index < 0 ? (step > 0 ? 0 : $lines.length - 1) : Math.max(0, Math.min($lines.length - 1, index + step));
        $(".materialLine").removeClass("is-current");
        $lines.eq(next).addClass("is-current")[0].scrollIntoView({block: "nearest"});
        return true;
    }

    $(document).on("keydown", function (event) {
        if (!$("#assets-view").hasClass("active") || !$("#materialList").hasClass("active") || $(".modal.show").length || event.altKey || event.isDefaultPrevented()) return;
        const $target = $(event.target);
        if ($target.is("textarea, select, input:not([type=checkbox]):not([type=radio])") || event.target.isContentEditable || $target.closest(".dropdown-menu").length) return;
        const command = event.ctrlKey || event.metaKey, key = event.key;
        const click = selector => { const $button = $(selector); if ($button.length && !$button.prop("disabled")) { event.preventDefault(); $button.trigger("click"); } };
        if ((key === "/" && !command) || (command && key.toLowerCase() === "k")) {
            if (!$("#materialAddSearch").length) return;
            event.preventDefault();
            $("#materialAddSearch").trigger("focus").trigger("select");
        } else if (command && key.toLowerCase() === "a") {
            if (!$("#materialAll").length) return;
            event.preventDefault();
            $("#materialAll").prop("checked", true).trigger("change");
        } else if (command) return;
        else if (key === "ArrowDown" || key === "ArrowUp") {
            // (the focus leaves a tab or button, so Space then ticks the line)
            if (moveCurrent(key === "ArrowDown" ? 1 : -1)) { event.preventDefault(); if ($target.is("input, a, button")) $target.trigger("blur"); }
        } else if (key === " ") {
            // On a button, link or box, Space does what it always does
            const $box = $(".materialLine.is-current .materialLineCheck");
            if (!$box.length || $target.is("button, a, input, label")) return;
            event.preventDefault();
            $box.prop("checked", !$box.prop("checked")).trigger("change");
        } else if (key === "Delete") click("#materialRemove");
        else if (key === "Escape") {
            $(".materialLineCheck, .materialUnitCheck, #materialAll").prop("checked", false);
            $(".materialLine").removeClass("is-current");
            showSelection();
        } else if (key.toLowerCase() === "n") click("#materialAddText");
        else if (key.toLowerCase() === "s") click("#materialAddSection");
    });

    show();
});
