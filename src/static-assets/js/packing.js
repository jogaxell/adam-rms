/*
 * The scanner page's jobs (v2, maintenance/barcode.twig): the list to choose one from, what the chosen one still needs, and
 * the pen for what has no code. Fetched again after every scan. Uses the page's scan log (checkInLine, scanRow, lookupEl)
 */
window.packing = (function () {
    var root = null, mode = null, chosen = {checkout: null, checkin: null}, shown = null, turn = 0, timer = null, everything = false, pen = false, logOpen = false;
    var GROUPS = {checkout: [["soon", "Going out"], ["later", "Later"], ["gone", "Out now"]], checkin: [["due", "Due back"], ["out", "Out"]]};
    var FULL = {prepared: "Fully packed", out: "Everything is out", checkin: "Everything is back"};

    function api(path, data) {
        return $.ajax({url: root + "/api/warehouse/" + path, type: "POST", data: data, cache: false, timeout: 20000});
    }
    function el(tag, classes, text) { return lookupEl(tag, classes || null, text === undefined ? null : text); }
    function plain(html) { return $("<div>").html(html || "").text(); }
    function icon(name) { return $("<i aria-hidden='true'>").addClass("fas " + name); }
    function job() { return chosen[mode] || null; }
    function status() { return mode === "checkin" ? $("#checkInStatus") : $("#checkOutStatus"); }
    function step() { return mode === "checkin" ? "checkin" : (status().find("option:selected").data("step") === "out" ? "out" : "prepared"); }
    /* How much of a line, a job or everything is done for the status chosen, and what is left */
    function progress(counts) {
        if (mode === "checkin") return {done: counts.back, total: counts.out, left: Math.max(0, counts.out - counts.back - counts.missing)};
        var done = step() === "out" ? counts.out : counts.picked;
        return {done: done, total: counts.total, left: Math.max(0, counts.total - done)};
    }

    function reached(unit) { return unit.rank >= {prepared: 1, out: 2, checkin: 3}[step()]; }

    /* ---- The jobs ---- */

    function jobCard(entry) {
        var now = mode === "checkin" ? {done: entry.back, total: entry.out} : {done: step() === "out" ? entry.out : entry.picked, total: entry.total};
        var card = $("<button type='button' class='pkJob'>").data("job", entry.id).attr("data-job", entry.id);
        el("span", "pkWhen", entry.when || "No date").appendTo(card);
        var text = el("span", "pkText").append(el("strong", null, entry.name), el("small", null, "#" + entry.number + (entry.client ? " · " + entry.client : ""))).appendTo(card);
        el("span", "pkBar").append($("<i>").css("width", (now.total ? Math.round(100 * now.done / now.total) : 0) + "%")).appendTo(text);
        var chips = el("span", "pkChips");
        if (entry.short) chips.append(el("span", "badge badge-danger", entry.short + " short"));
        if (entry.overdue) chips.append(el("span", "badge badge-danger", "Overdue"));
        if (entry.missing) chips.append(el("span", "badge badge-warning", entry.missing + " missing"));
        if (chips.children().length) chips.appendTo(text);
        el("span", "pkCount", now.done + "/" + now.total).appendTo(card);
        return card;
    }
    function showJobs(jobs) {
        var $list = $("#packing").empty();
        if (!jobs.length) return void el("p", "text-muted text-center py-4 mb-0", mode === "checkin" ? "Nothing is out" : "No job to check out").appendTo($list);
        if (jobs.length > 10) $("<input type='search' class='form-control form-control-sm mb-2' id='pkSearch' placeholder='Search jobs' aria-label='Search jobs' autocomplete='off'>").appendTo($list);
        GROUPS[mode].forEach(function (group) {
            var entries = jobs.filter(function (entry) { return entry.group === group[0]; });
            if (!entries.length) return;
            var $group = el("div", "pkGroup").append(el("h2", "pkTitle", group[1]).append(el("span", null, entries.length))).appendTo($list);
            var $cards = el("div", "pkCard").appendTo($group);
            entries.forEach(function (entry) { jobCard(entry).appendTo($cards); });
        });
    }

    /* ---- What the job needs ---- */

    function line(row, before) {
        var now = progress(row), counted = row.kind !== "package" && row.total > 0;
        var usable = pen && counted && row.may && now.left > 0;
        var $row = $(usable ? "<button type='button'>" : "<div>").addClass("pkLine pkLine-" + (row.kind === "text" && counted ? "counted" : row.kind)).attr("data-line", row.id).css("--depth", row.depth);
        if (counted && !now.left) $row.addClass("is-done");
        if (counted && before && before[row.id] !== undefined && now.done > before[row.id]) $row.addClass("is-hit");
        el("span", "pkQuantity", counted ? now.done : "").append(counted ? el("small", null, "/" + now.total) : "").appendTo($row);
        var text = el("span", "pkText").append(el("span", "pkName", row.name)).appendTo($row);
        var chips = el("span", "pkChips");
        if (row.short) chips.append(el("span", "badge badge-danger", row.short + " short"));
        Object.keys(row.problems || {}).forEach(function (problem) { chips.append(el("span", "badge " + (problem === "Inspection due" ? "badge-warning" : "badge-danger"), row.problems[problem] + " " + problem.toLowerCase())); });
        // Not our own: another business's stock, or a supplier's
        if (row.owner) chips.append(subHireBadge(row.owner, row.owner));
        row.suppliers.forEach(function (supplier) { chips.append(subHireBadge(supplier.quantity + (supplier.name ? "× " + supplier.name : " sub-hired"), supplier.name)); });
        if (chips.children().length) chips.appendTo(text);
        // Which assets it is about: those there already are filled
        if (row.units.length && scannerSettings.get("tags")) {
            var tags = el("span", "pkChips pkTags").appendTo(text);
            row.units.slice(0, 12).forEach(function (unit) { el("span", "pkTag" + (reached(unit) ? " is-there" : "") + (unit.missing ? " is-missing" : ""), aTag(unit.tag)).appendTo(tags); });
            if (row.units.length > 12) el("span", "small", "+" + (row.units.length - 12)).appendTo(tags);
        }
        if (row.comment) el("span", "pkComment", row.comment).appendTo(text);
        if (usable) $row.append(icon("fa-plus")).attr("aria-label", row.name + ", " + now.done + " of " + now.total);
        else if (counted && !now.left) $row.append(icon("fa-check"));
        return $row;
    }
    function showJob(data, before) {
        var now = progress(data.job), full = now.total > 0 && !now.left;
        $("#packingName").text(data.job.name);
        $("#packingCount").text(now.done + "/" + now.total).toggleClass("text-success", full);
        $("#packingBar").css("width", (now.total ? Math.round(100 * now.done / now.total) : 0) + "%");
        var $list = $("#packing").empty();
        if (full) el("div", "pkFull").append(icon("fa-check-circle"), el("strong", null, FULL[step()]), el("span", null, now.done + " of " + now.total)).attr("role", "status").appendTo($list);
        if (mode === "checkin" && !now.total) el("p", "text-muted text-center py-4 mb-0", "Nothing is out").appendTo($list);
        $("<div class='btn-group btn-group-sm btn-block mb-2' role='group' aria-label='Show'>").append(
            [["left", "Left", now.left], ["all", "All", now.total]].map(function (view) {
                var on = (view[0] === "all") === everything;
                return $("<button type='button' class='btn pkView'>").addClass(on ? "btn-primary" : "btn-default").attr({"data-view": view[0], "aria-pressed": on ? "true" : "false"}).text(view[1] + " ").append(el("b", null, view[2]));
            })).appendTo($list);
        data.sections.forEach(function (section) {
            var rows = section.rows.filter(function (row, index) {
                if (row.kind === "text" && !row.total) return everything || !full;
                if (mode === "checkin" && row.total && !row.out) return false;
                if (row.total) return everything || progress(row).left > 0;
                // A package, or a line of none: as long as something of what comes with it is shown
                for (var next = index + 1; next < section.rows.length && section.rows[next].depth > row.depth; next++) {
                    if (section.rows[next].total && (everything || progress(section.rows[next]).left > 0)) return true;
                }
                return everything && mode !== "checkin";
            });
            if (!rows.length) return;
            var $group = el("div", "pkGroup").appendTo($list);
            if (section.name) el("h2", "pkTitle", section.name).appendTo($group);
            var $card = el("div", "pkCard").appendTo($group);
            rows.forEach(function (row) { line(row, before).appendTo($card); });
        });
    }
    function donePerLine(data) {
        var done = {};
        data.sections.forEach(function (section) { section.rows.forEach(function (row) { done[row.id] = progress(row).done; }); });
        return done;
    }

    /* ---- Fetching ---- */

    function head() {
        var open = !!job();
        $("#packingHead").toggleClass("d-none", !open);
        $("#packingPen").toggleClass("d-none", !open).toggleClass("btn-primary", pen).toggleClass("btn-default", !pen).attr("aria-pressed", pen ? "true" : "false");
        $(".barcode-lookup").toggleClass("packing-open", open);
        drawLog();
    }
    function load() {
        if (!mode) return;
        var mine = ++turn, id = job(), forMode = mode;
        clearTimeout(timer);
        (id ? api("job.php", {projects_id: id}) : api("jobs.php", {mode: mode})).done(function (answer) {
            if (mine !== turn || forMode !== mode) return;
            if (!answer || !answer.result) {
                if (id && answer && answer.error && answer.error.code === "NOTFOUND") return open(null); // Deleted, or another business's
                return void $("#packing").empty().append(el("p", "text-danger text-center py-4 mb-0", plain(answer && answer.error && answer.error.message) || "That could not be loaded"));
            }
            if (!id) {
                shown = null;
                return showJobs(answer.response.jobs);
            }
            var same = shown && shown.job.id === answer.response.job.id && shown.step === step() ? shown : null;
            var leftBefore = same ? progress(same.job).left : null, before = same ? donePerLine(same) : null;
            shown = answer.response;
            shown.step = step();
            showJob(shown, before);
            var now = progress(shown.job);
            if (leftBefore > 0 && !now.left && now.total) scanFeedback("finish");
        }).fail(function () {
            if (mine === turn && !$("#packing").children().length) el("p", "text-muted text-center py-4 mb-0", "Could not be loaded").appendTo("#packing");
        });
    }
    function redraw() {
        head();
        if (shown && job() === shown.job.id) {
            shown.step = step();
            showJob(shown, null);
        }
    }
    function open(id) {
        chosen[mode] = id ? parseInt(id, 10) : null;
        shown = null;
        everything = scannerSettings.get("view") === "all";
        logOpen = false;
        if (!chosen[mode]) pen = false;
        try { sessionStorage.setItem("adamrms.packing." + mode, chosen[mode] || ""); } catch (e) {}
        $("#packing").empty();
        $("#packingName, #packingCount").text("");
        if (mode === "checkout") $("#checkOutJob").val(chosen[mode] || "");
        head();
        load();
    }

    /* Only the latest scan stands above a job's list; the ones before open on a tap */
    function drawLog() {
        var older = $("#checkInLog .alert").length - 1;
        $("#packingEarlier").toggleClass("d-none", !job() || older < 1).text(logOpen ? "Show the last only" : older + " earlier");
        $("#checkInLog").toggleClass("is-open", logOpen);
    }

    /* ---- The pen ---- */

    /* What was set by hand or packed into a case, with its undo */
    function logSet(response, name, forMode) {
        var $line = checkInLine(response.warnings.length ? "problem" : "done");
        if (response.warnings.length) $line.removeClass("alert-danger").addClass("alert-warning");
        var $row = scanRow($line, response.tags.length && response.tags.length <= 6 ? response.tags.map(aTag).join(", ") : response.count + "× " + name, response.assetsAssignmentsStatus_name, [response.tags.length && response.tags.length <= 6 ? name : "", response.subHired ? response.subHired + " sub-hired" : "", response.inside ? response.inside + " inside" : ""], null);
        response.warnings.forEach(function (warning) { el("div", "scanOther", warning).appendTo($line); });
        $("<button type='button' class='btn btn-xs btn-light pk-undo'>").data({undo: response.undo, mode: forMode}).text("Undo").appendTo($row);
    }
    /* The contents of a case that isn't fixed (caseContents.js) */
    function contentsFor(projectId) {
        return {
            send: function (endpoint, data) { return api(endpoint, $.extend({projects_id: projectId}, data)); },
            done: function (response) { logSet(response, "in " + aTag(response.packedInto), "checkout"); load(); },
            failed: function (message) { scanRow(checkInLine("problem"), "Contents", "", [plain(message) || "No connection. Not saved"], null); }
        };
    }

    function set(lineId, name, values) {
        var data = $.extend({projects_id: job(), projectsLines_id: lineId, status: status().val()}, values), forMode = mode;
        $("#packing .pkLine").prop("disabled", true);
        return caseChoice.post(function (more) { return api("pen.php", more); }, data).done(function (answer) {
            if (!answer || !answer.result) {
                if (answer && answer.error && answer.error.code === "INCASE") return; // Closed without an answer
                scanRow(checkInLine("problem"), name, "", [plain(answer && answer.error && answer.error.message) || "That could not be saved"], null);
                return;
            }
            logSet(answer.response, name, forMode);
            if (answer.response.caseContents.length && forMode === "checkout") caseContents.ask(contentsFor(data.projects_id), answer.response.caseContents);
        }).fail(function () {
            scanRow(checkInLine("problem"), name, "No connection. Not saved", [], null);
        }).always(function () {
            $("#packing .pkLine").prop("disabled", false);
            load();
        });
    }
    /* Nothing goes out or comes back without saying which: the units are ticked, only sub-hired ones are counted */
    function chooseUnits(lineId, name) {
        $("#packing .pkLine").prop("disabled", true);
        api("penUnits.php", {projects_id: job(), projectsLines_id: lineId, status: status().val()}).done(function (answer) {
            if (!answer || !answer.result) return void scanRow(checkInLine("problem"), name, "", [plain(answer && answer.error && answer.error.message) || "Could not be loaded"], null);
            var response = answer.response;
            unitDialog({
                title: name, verb: {prepared: "Pick", out: "Check out", checkin: "Check in"}[step()], open: response.open, empty: mode === "checkin" ? "Nothing of this is out" : "No units to choose",
                rows: response.units.map(function (unit) {
                    return {value: unit.assets_id, tag: aTag(unit.tag), codes: unit.codes, isNew: !unit.chosen, usable: unit.reason === null && (unit.chosen || response.open > 0), fill: function ($text) {
                        $text.append(el("b", null, aTag(unit.tag)));
                        if (unit.chosen && mode !== "checkin") $text.append(el("span", "badge badge-info ml-2", "chosen for this line"));
                        if (unit.location) $text.append(el("small", null, unit.location));
                        if (unit.reason) $text.append(el("small", "text-danger", unit.reason));
                        if (unit.warning) $text.append(el("small", "text-warning", unit.warning));
                    }};
                }),
                counts: response.subHires.map(function (subHire) { return {id: subHire.id, label: subHire.text ? "Quantity" : "Sub-hired" + (subHire.supplier ? " from " + subHire.supplier : ""), max: subHire.left}; }),
                done: function (ids, counts) { set(lineId, name, {"assets_id": ids, subHires: counts}); }
            });
        }).fail(function () {
            scanRow(checkInLine("problem"), name, "No connection", [], null);
        }).always(function () { $("#packing .pkLine").prop("disabled", false); });
    }

    $(function () {
        root = $("#packing").data("root");
        if (root === undefined) return;
        everything = scannerSettings.get("view") === "all";
        try { ["checkout", "checkin"].forEach(function (name) { chosen[name] = parseInt(sessionStorage.getItem("adamrms.packing." + name), 10) || null; }); } catch (e) {}
        $("#packing").on("click", ".pkJob", function () {
            $("#checkInLog").empty();
            var id = $(this).data("job");
            if (mode === "checkout") $("#checkOutJob").val(id).trigger("change");
            else open(id);
        }).on("click", ".pkView", function () {
            everything = $(this).data("view") === "all";
            redraw();
        }).on("click", "button.pkLine", function () {
            chooseUnits($(this).data("line"), $(this).find(".pkName").text());
        }).on("input", "#pkSearch", function () {
            var term = this.value.trim().toLowerCase();
            $("#packing .pkJob").each(function () { $(this).toggleClass("d-none", this.textContent.toLowerCase().indexOf(term) < 0); });
            $("#packing .pkGroup").each(function () { $(this).toggleClass("d-none", !$(this).find(".pkJob:not(.d-none)").length); });
        });
        $("#packingBack").on("click", function () {
            $("#checkInLog").empty();
            if (mode === "checkout") $("#checkOutJob").val("").trigger("change");
            else open(null);
        });
        $("#packingPen").on("click", function () { pen = !pen; redraw(); });
        $("#packingEarlier").on("click", function () { logOpen = !logOpen; drawLog(); });
        $("#checkOutStatus, #checkInStatus").on("change", function () { job() ? redraw() : load(); });
        $("#checkInLog").on("click", ".pk-undo", function () {
            var $button = $(this).prop("disabled", true);
            api("penUndo.php", {undo: JSON.stringify($button.data("undo")), mode: $button.data("mode")}).done(function (answer) {
                if (!answer || !answer.result) return void $button.replaceWith(el("span", "small", plain(answer && answer.error && answer.error.message) || "Not undone"));
                scanFeedback("undo");
                $button.closest(".alert").addClass("ci-undone");
                $button.replaceWith(el("span", "badge badge-secondary", answer.response.failed ? "Partly undone" : "Undone"));
                load();
            }).fail(function () { $button.prop("disabled", false); });
        });
        $(document).on("serverConnection:back", load).on("scannerSettings:changed", function () {
            everything = scannerSettings.get("view") === "all";
            redraw();
        });
    });

    return {
        /* The page's mode: checkout, checkin, or anything else for neither */
        show: function (next) {
            mode = GROUPS[next] ? next : null;
            $("#packing").empty().toggle(!!mode);
            shown = null;
            pen = false;
            if (!mode) {
                turn++;
                $("#packingHead, #packingPen, #packingEarlier").addClass("d-none");
                $(".barcode-lookup").removeClass("packing-open");
                return;
            }
            if (mode === "checkout") $("#checkOutJob").val(chosen.checkout || "");
            head();
            load();
        },
        open: open,
        job: job,
        logged: drawLog,
        contentsFor: contentsFor,
        /* After a scan. Several quick ones fetch once */
        changed: function () { clearTimeout(timer); timer = setTimeout(load, 150); }
    };
})();
