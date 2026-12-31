/*
 * A dialog with a list of units to tick (v2): Asset Dispatch and the scanner page. A filter for long lists and "Select all".
 * No more new ones (not yet on the line) than it still wants are ticked. counts are things without units, as sub-hired ones.
 * With groups ([{key, name, limit, open}], rows with a group) each has its heading and takes no more than limit, of them no more new than open.
 * hidden rows show once they are searched for or scanned, to say why they can't be ticked.
 * unitDialog({title, verb, note, empty, open, rows: [{value, tag, codes, isNew, group, hidden, usable, fill($text)}], counts: [{id, label, max}], done(values, counts), cancel, closed()})
 */
window.unitDialog = function (options) {
    const $body = $("<div>");
    // The page's scan field for dialogs, with its camera, is in here while the dialog is open
    const $scanner = $("#dialogScanner"), scanner = options.rows.length && $scanner.length ? window.barcodeScanner.Dialog : null, $home = $scanner.parent();
    const $said = $("<div class='dPickSaid small text-danger' aria-live='polite'>");
    if (scanner) $body.append($scanner.removeClass("d-none"), $said);
    const groups = options.groups || [{limit: Infinity, open: options.open}];
    const groupOf = key => groups.find(group => group.key === key) || groups[0];
    if (options.note) $("<p class='small text-muted mb-2'>").text(options.note).appendTo($body);
    const $search = $("<input type='search' class='form-control form-control-sm mb-2' placeholder='Filter…' aria-label='Filter the units'>");
    if (options.rows.length > 8) $search.appendTo($body);
    const $all = $("<input type='checkbox' class='dPickAllBox'>");
    if (options.rows.length && !options.groups) $("<label class='dPickAll'>").append($all, $("<span>").text(options.open && options.rows.filter(unit => unit.usable && unit.isNew).length > options.open ? "Select " + (options.open + options.rows.filter(unit => unit.usable && !unit.isNew).length) : "Select all")).appendTo($body);
    // Several groups: how far each is, and the way to it
    const $jump = $("<div class='dPickJump'>");
    if (groups.length > 1) $jump.appendTo($body);
    const $list = $("<div class='dPickList'>").appendTo($body);
    options.rows.forEach(function (unit, i) {
        if (options.groups && (!i || options.rows[i - 1].group !== unit.group)) $("<div class='dPickGroup'>").attr("data-group", unit.group).append($("<span>").text(groupOf(unit.group).name), $("<span class='dPickOf'>")).appendTo($list);
        const $row = $("<label class='dPickRow'>").toggleClass("is-disabled", !unit.usable).toggleClass("d-none", !!unit.hidden).data("hidden", !!unit.hidden).appendTo($list);
        $("<input type='checkbox'>").val(unit.value).prop("disabled", !unit.usable).data({"new": !!unit.isNew, codes: [unit.tag].concat(unit.codes || []).map(code => String(code).toLowerCase()), group: unit.group}).appendTo($row);
        unit.fill($("<span>").appendTo($row));
    });
    if (groups.length > 1) groups.forEach(group => $("<button type='button' class='btn btn-sm btn-default'>").attr("data-group", group.key).append($("<span>").text(group.name), $("<b>"))
        .on("click", () => { const $head = $list.find(".dPickGroup").filter((i, el) => el.dataset.group === String(group.key)); $list[0].scrollTop += $head.next()[0].getBoundingClientRect().top - $list[0].getBoundingClientRect().top - $head.outerHeight(); }).appendTo($jump));
    const counted = (options.counts || []).map(function (item) {
        const $count = $("<input type='text' inputmode='numeric' class='form-control text-center' value='0'>").attr("aria-label", item.label);
        const set = value => { $count.val(Math.min(item.max, Math.max(0, parseInt(value, 10) || 0))); update(); };
        const step = (change, icon, label) => $("<button type='button' class='btn btn-default'>").attr("aria-label", label).append($("<i class='fas'>").addClass(icon)).on("click", () => set(Number($count.val()) + change));
        $count.on("change", function () { set(this.value); }).on("keydown", function (event) { if (event.key === "Enter") { event.preventDefault(); set(this.value); } });
        $("<div class='dPickCount'>").attr("data-count", item.id).append($("<span>").text(item.label), $("<div class='input-group input-group-sm'>").append(
            $("<div class='input-group-prepend'>").append(step(-1, "fa-minus", "One less")), $count, $("<div class='input-group-append'>").append($("<span class='input-group-text'>").text("/ " + item.max), step(1, "fa-plus", "One more")))).appendTo($body);
        return {id: item.id, value: () => Number($count.val()) || 0};
    });
    if (!options.rows.length && !counted.length) $list.text(options.empty);
    $list.toggleClass("d-none", !options.rows.length && counted.length > 0);
    const dialog = bootbox.dialog({
        title: $("<div>").text(options.title).html(), message: $body, onEscape: true, scrollable: true,
        buttons: {
            cancel: {label: options.cancel || "Cancel", className: "btn-default"},
            ok: {label: options.verb, className: "btn-primary dPickConfirm", callback: function () {
                const chosen = $list.find("input:checked").map((i, el) => Number(el.value)).get();
                const counts = Object.fromEntries(counted.map(item => [item.id, item.value()]).filter(item => item[1] > 0));
                if (!chosen.length && !Object.keys(counts).length) return false;
                options.done(chosen, counts);
            }},
        },
    });
    if (scanner) {
        window.dialogScanned = value => scanned(value);
        dialog.on("shown.bs.modal", () => setTimeout(scanner.focus, 50));
        // Back before the dialog is removed with all in it
        dialog.on("hide.bs.modal", function () {
            scanner.stop();
            window.dialogScanned = null;
            $scanner.addClass("d-none").appendTo($home);
        });
    }
    if (options.closed) dialog.on("hidden.bs.modal", () => options.closed());
    const usable = () => $list.children(".dPickRow:not(.d-none):not(.is-disabled)").find("input");
    const update = function () {
        const $checked = $list.find("input:checked");
        groups.forEach(function (group) {
            const $in = $list.find("input").filter((i, el) => $(el).data("group") === group.key), ticked = $in.filter(":checked").length;
            const full = {any: ticked >= group.limit, fresh: $in.filter((i, el) => el.checked && $(el).data("new")).length >= group.open};
            $in.each(function () {
                if (!this.checked && !$(this).closest(".dPickRow").hasClass("is-disabled")) this.disabled = full.any || ($(this).data("new") && full.fresh);
            });
            if (options.groups) $list.find(".dPickGroup").filter((i, el) => el.dataset.group === String(group.key)).find(".dPickOf").text(ticked + " / " + group.limit);
            $jump.children().filter((i, el) => el.dataset.group === String(group.key)).toggleClass("is-full", ticked >= group.limit).find("b").text(ticked + " / " + group.limit);
        });
        const $shown = usable(), ticked = $shown.filter(":checked").length;
        const full = ticked > 0 && !$shown.filter(":not(:checked):not(:disabled)").length;
        $all.prop({checked: full, indeterminate: !full && ticked > 0, disabled: !$shown.length});
        const total = $checked.length + counted.reduce((sum, item) => sum + item.value(), 0);
        dialog.find(".dPickConfirm").prop("disabled", !total).text(total ? options.verb + " " + total : options.verb);
    };
    $all.on("change", function () {
        const on = this.checked, $shown = usable();
        if (!on) $shown.prop("checked", false);
        if (on) groups.forEach(function (group) {
            const $in = $list.find("input").filter((i, el) => $(el).data("group") === group.key);
            let any = group.limit - $in.filter(":checked").length, fresh = group.open - $in.filter((i, el) => el.checked && $(el).data("new")).length;
            $shown.filter((i, el) => $(el).data("group") === group.key && !el.checked).each(function () {
                const isNew = $(this).data("new");
                if (any < 1 || (isNew && fresh < 1)) return;
                this.checked = true;
                any--;
                if (isNew) fresh--;
            });
        });
        update();
    });
    $list.on("change", "input", update);
    $search.on("input", function () {
        const term = this.value.trim().toLowerCase();
        $list.children(".dPickRow").each(function () { $(this).toggleClass("d-none", term ? !$(this).text().toLowerCase().includes(term) : $(this).data("hidden")); });
        $list.children(".dPickGroup").each(function () { $(this).toggleClass("d-none", !$(this).nextUntil(".dPickGroup", ".dPickRow:not(.d-none)").length); });
        update();
    });
    /* A scan ticks its unit, or says why not */
    function scanned(code) {
        const $box = $list.find("input").filter((i, el) => ($(el).data("codes") || []).indexOf(code.toLowerCase()) >= 0);
        const $row = $box.closest(".dPickRow").removeClass("d-none"), before = $box.prop("checked");
        if ($box.length && !$box[0].disabled) $box.prop("checked", true);
        const done = $box.length && $box[0].checked;
        $said.text(done ? "" : !$box.length ? code + " isn't in this list" : $row.hasClass("is-disabled") ? code + " can't be ticked" : code + ": no more fit");
        if (window.scanFeedback) scanFeedback(!$box.length ? "unknown" : !done ? "problem" : before ? "already" : "done");
        if ($box.length) $box[0].scrollIntoView({block: "center"});
        update();
    }
    // Without the field's focus too: what a scanner types while the list is open. Its Enter must not press a button
    let typed = "", last = 0;
    dialog[0].addEventListener("keydown", function (event) {
        if ($(event.target).is("input[type=search], input[type=text]") || event.ctrlKey || event.metaKey || event.altKey) return;
        if (Date.now() - last > 300) typed = "";
        last = Date.now();
        if (event.key.length === 1 && (event.key !== " " || typed)) typed += event.key;
        else if (event.key === "Enter" && typed.length > 1) {
            event.preventDefault();
            event.stopPropagation();
            scanned(typed);
            typed = "";
        }
    }, true);
    update();
};
