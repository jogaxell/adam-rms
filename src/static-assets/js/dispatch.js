/* Asset Dispatch (project/dispatch). The server renders the list; this scans, saves changes and fetches the list again */
$(function () {
    const $root = $("#dispatch");
    if (!$root.length) return;
    const project = $root.data("project");
    const api = $root.data("api");
    const info = JSON.parse(document.getElementById("dispatchData").textContent);
    const toast = Swal.mixin({toast: true, position: "top-end", showConfirmButton: false, timer: 3500});
    const RANKS = {pick: 0, prepared: 1, out: 2, back: 3};
    const storeKey = "adamrms.dispatch." + project;
    const stored = (function () { try { return JSON.parse(localStorage.getItem(storeKey)) || {}; } catch (e) { return {}; } })();
    // The location chosen for scans is only kept for this visit: the next one starts at the job's venue again
    const session = (function () { try { return sessionStorage.getItem(storeKey + ".location"); } catch (e) { return null; } })();
    const remember = function (values) { try { localStorage.setItem(storeKey, JSON.stringify(Object.assign(stored, values))); } catch (e) {} };
    const plain = html => $("<div>").html(html || "").text();
    const send = (endpoint, data) => $.ajax({url: api + endpoint, type: "POST", data: data, cache: false, timeout: 20000});
    // A unit inside a case asks first, then the same request goes again
    const post = (endpoint, data) => caseChoice.post(values => send(endpoint, values), data);
    const errorText = (answer, fallback) => plain(answer && answer.error && answer.error.message) || fallback;

    let filter = stored.filter || "";
    let changed = false; // The other tabs show figures that a change here made old
    const openLines = new Set();
    const picked = new Set(), pickedSubs = new Set(); // Ticked units and sub-hires

    /* ---- What is shown and ticked ---- */

    const matches = {
        unit: el => !filter || (filter === "problem" ? el.dataset.problem === "1" : el.dataset.bucket === filter),
        sub: el => !filter || el.dataset.buckets.split(" ").includes(filter),
    };
    const lines = () => $root.find(".dLine");
    /** The line and everything that comes with it */
    const subtree = $line => $line.add(lines().filter((i, el) => String(el.dataset.ancestors).split(" ").includes(String($line.data("line")))));
    const selectable = $lines => ({
        units: $lines.find(".dUnit[data-unit]").filter((i, el) => matches.unit(el) && $(el).find(".dUnitCheck").length).map((i, el) => Number(el.dataset.unit)).get(),
        subs: $lines.find(".dSubHire").filter((i, el) => matches.sub(el)).map((i, el) => Number(el.dataset.subhire)).get(),
    });

    function show() {
        if (filter && !$root.find(".dFilter[data-filter='" + filter + "']").length) filter = "";
        $root.find(".dFilter").each(function () {
            const active = ($(this).data("filter") || "") === filter;
            $(this).toggleClass("active", active).attr("aria-pressed", active ? "true" : "false");
        });
        lines().each(function () {
            const counts = $(this).data("counts");
            $(this).toggleClass("d-none", !!filter && !counts[filter]);
            const open = openLines.has($(this).data("line"));
            $(this).find(".dToggle[aria-expanded]").attr("aria-expanded", open ? "true" : "false");
            $(this).find(".dUnits").toggleClass("d-none", !open);
        });
        $root.find(".dUnit[data-unit]").each(function () { $(this).toggleClass("d-none", !matches.unit(this)); });
        $root.find(".dSubHire").each(function () { $(this).toggleClass("d-none", !matches.sub(this)); });
        $root.find(".dOpen").toggleClass("d-none", !!filter && filter !== "pick");
        $root.find(".dSection").each(function () { $(this).toggleClass("d-none", !$(this).find(".dLine:not(.d-none)").length); });
        $root.find(".dEmpty").toggleClass("d-none", !!$root.find(".dLine:not(.d-none)").length);
        showSelection();
    }

    function showSelection() {
        // What can't be seen any more isn't ticked, so nothing is changed unnoticed
        const all = selectable(lines());
        [[picked, all.units], [pickedSubs, all.subs]].forEach(([set, ids]) => set.forEach(id => { if (!ids.includes(id)) set.delete(id); }));
        $root.find(".dUnitCheck").each(function () { this.checked = picked.has(Number($(this).closest(".dUnit").data("unit"))); });
        $root.find(".dSubCheck").each(function () { this.checked = pickedSubs.has(Number($(this).closest(".dSubHire").data("subhire"))); });
        const mark = function (box, ids) {
            const count = ids.units.filter(id => picked.has(id)).length + ids.subs.filter(id => pickedSubs.has(id)).length;
            const total = ids.units.length + ids.subs.length;
            box.disabled = !total;
            box.checked = total > 0 && count === total;
            box.indeterminate = count > 0 && count < total;
        };
        $root.find(".dLineCheck").each(function () { mark(this, selectable(subtree($(this).closest(".dLine")))); });
        const box = $root.find("#dSelectAll")[0];
        if (box) mark(box, all);
        let count = picked.size;
        pickedSubs.forEach(id => count += Number($root.find(".dSubHire[data-subhire='" + id + "']").data("quantity")));
        $("#dBulkCount").text(count + " selected");
        $("#dBulk").toggleClass("d-none", !count);
        $root.toggleClass("has-selection", !!count);
        $("#dBulkLocation").prop("disabled", !picked.size);
    }

    const tick = function (ids, on) {
        ids.units.forEach(id => on ? picked.add(id) : picked.delete(id));
        ids.subs.forEach(id => on ? pickedSubs.add(id) : pickedSubs.delete(id));
        showSelection();
    };
    $root.on("change", ".dLineCheck", function () { tick(selectable(subtree($(this).closest(".dLine"))), this.checked); });
    $root.on("change", "#dSelectAll", function () { tick(selectable(lines()), this.checked); });
    $root.on("change", ".dUnitCheck", function () { tick({units: [Number($(this).closest(".dUnit").data("unit"))], subs: []}, this.checked); });
    $root.on("change", ".dSubCheck", function () { tick({units: [], subs: [Number($(this).closest(".dSubHire").data("subhire"))]}, this.checked); });
    $("#dBulkClear").on("click", () => { picked.clear(); pickedSubs.clear(); showSelection(); });

    $root.on("click", ".dFilter", function () {
        const chosen = $(this).data("filter") || "";
        filter = filter === chosen ? "" : chosen;
        remember({filter: filter});
        show();
    });
    function toggle($line) {
        const id = $line.data("line");
        if (openLines.has(id)) openLines.delete(id); else openLines.add(id);
        show();
    }
    $root.on("click", "button.dToggle, .dShow", function () { toggle($(this).closest(".dLine")); });
    $root.on("click", ".dName", function (event) {
        const $line = $(this).closest(".dLine");
        if (!$(event.target).closest("a, button").length && $line.find("button.dToggle").length) toggle($line);
    });

    /* ---- Fetching the list again ---- */

    let reloads = 0, timer = null, mouseDown = false;
    // Replacing the list between the press and the release of a button would lose the click
    $(document).on("mousedown touchstart", () => { mouseDown = true; }).on("mouseup touchend touchcancel dragend contextmenu", () => { mouseDown = false; });
    /** What is left to pick, to take out and to bring back */
    function left() {
        const count = filter => Number($root.find(".dFilter[data-filter='" + filter + "'] b").text()) || 0;
        return {pick: count("pick"), out: count("pick") + count("checkout"), back: count("pick") + count("checkout") + count("out") + count("checkin")};
    }
    function finished(before, now) {
        const step = ["back", "out", "pick"].find(step => before[step] && !now[step]);
        if (!step) return;
        scanFeedback("finish");
        toast.fire({type: "success", title: {pick: "Fully packed", out: "Everything is out", back: "Everything is back"}[step]});
    }
    $(document).on("serverConnection:back", () => reload());

    function reload(note) {
        changed = true;
        if (note) toast.fire(note);
        clearTimeout(timer);
        timer = setTimeout(function fetch() {
            // Not while a menu is open, as it would go with the old list
            if ($root.find("#dispatchList .dropdown-menu.show").length) return void (timer = setTimeout(fetch, 300));
            const current = ++reloads;
            $.get(location.pathname, {id: project, part: "dispatch"}, function put(html) {
                if (current !== reloads) return;
                // Nor while a number is half typed
                const active = document.activeElement, typing = active && $(active).is(".dSubCount");
                if (mouseDown || (typing && String(active.value) !== String($(active).closest(".dSubHire").attr("data-" + active.dataset.step)))) return void setTimeout(() => put(html), 100);
                const focused = typing ? {sub: $(active).closest(".dSubHire").data("subhire"), step: active.dataset.step} : null;
                const scroll = $(window).scrollTop();
                const before = left();
                $("#dispatchList").replaceWith(html);
                finished(before, left());
                show();
                if (focused) $root.find(".dSubHire[data-subhire='" + focused.sub + "'] .dSubCount[data-step=" + focused.step + "]").trigger("focus").trigger("select");
                $(window).scrollTop(scroll);
            }).fail(answer => { if (answer.status) location.reload(); }); // Without a connection the screen says so, and it is fetched again after
        }, 100);
    }
    $(document).on("show.bs.tab", "#nav-bar a", function () {
        if (changed && this.hash !== "#assets-board") { location.hash = this.hash; location.reload(); }
    });

    /* ---- Scanning ---- */

    const $mode = $("#dScanStatus"), $location = $("#dScanLocation");
    const REPEAT = 8000; // A second scan this soon is taken for the same one, so it doesn't move the unit on twice
    const recent = {};

    function log(kind, title, detail, sound, source) {
        const icons = {success: "fa-check-circle", warning: "fa-exclamation-triangle", danger: "fa-times-circle", info: "fa-info-circle"};
        const $log = $("#dLog").removeClass("d-none");
        $log.find(".dLogMore").remove();
        const $line = $("<div>").addClass("dLogLine dLogLine-" + kind).append($("<i>").addClass("fas fa-fw " + icons[kind]));
        const $text = $("<span>").append($("<strong>").text(title));
        if (detail) $text.append(document.createTextNode(" " + detail));
        // The code exists in another of the user's businesses too, so the scan may have meant that asset
        if (((source || {}).sameCode || []).length) $text.append($("<small class='dLogOther'>").append("<i class='fas fa-exclamation-triangle mr-1'></i>", document.createTextNode("Same code at " + source.sameCode.join(", "))));
        $log.prepend($line.append($text));
        $log.children(".dLogLine").slice(30).remove();
        const older = $log.children(".dLogLine").length - 1;
        if (older) $log.append($("<button type='button' class='btn btn-link btn-sm p-0 dLogMore'>").text($log.hasClass("is-open") ? "Show the last only" : older + " earlier"));
        $log.scrollTop(0);
        scanFeedback(sound || (kind === "danger" ? "problem" : kind === "warning" ? "problem" : "done"));
        return $line;
    }
    $root.on("click", ".dLogMore", function () {
        const open = $("#dLog").toggleClass("is-open").hasClass("is-open");
        $(this).text(open ? "Show the last only" : ($("#dLog .dLogLine").length - 1) + " earlier");
    });
    const action = ($line, text) => $("<button type='button' class='btn btn-sm btn-default'>").text(text).appendTo($line);

    function scanData(value, type) {
        const data = {text: value, assetsAssignments_status: $mode.val(), projects_id: project, recordScan: "location", scanned: "true"};
        if (type && type !== "UNKNOWN") data.type = type;
        const where = $location.val() || "none";
        if (where === "project" || where === "storage") data.locationType = where;
        else if (where.indexOf("barcode:") === 0) Object.assign(data, {locationType: "barcode", location: where.substring(8)});
        return data;
    }
    /** A barcode first, then a typed tag. A tag of a unit on this job also wins over another asset's barcode */
    function sendScan(data) {
        if (!$location.length) return post("projects/assets/setStatusByTag.php", data);
        const onJob = $root.find(".dUnit[data-unit]").filter((i, el) => el.dataset.tag === data.text).length > 0;
        return post("projects/assets/setStatusBarcode.php", data).then(function (answer) {
            const code = !answer.result && answer.error && answer.error.code;
            return code === "NOTFOUND" || (code === "NOTASSIGNED" && onJob) ? post("projects/assets/setStatusByTag.php", data) : answer;
        });
    }

    function succeeded(answer, data, prefix) {
        const response = answer.response;
        const title = plain(aTag(response.assets_tag)) + " " + (response.assetTypes_name || "");
        let detail = (prefix ? prefix + " " : "") + (response.bound ? "chosen " : "") + "→ " + response.assetsAssignmentsStatus_name;
        if (response.already) detail += " (already)";
        if (response.inside) detail += " · with " + response.inside + " inside";
        if (response.packedInto) detail += " · packed into " + response.packedInto;
        if (response.location_name) detail += " · " + response.location_name;
        else if (response.locationSkipped === "NOSTORAGELOCATION") detail += " · no storage location set";
        let kind = response.locationSkipped ? "warning" : "success";
        if (response.inspection) { kind = "warning"; detail += " · " + plain(response.inspection); }
        const $line = log(kind, title, detail, response.inspection ? "problem" : response.already ? "already" : "done", response);
        if (response.undo) action($line, "Undo").addClass("dUndo").one("click", function () {
            const $button = $(this).prop("disabled", true);
            post("projects/assets/undoStatus.php", {undo: JSON.stringify(response.undo)}).done(function (result) {
                if (!result.result) return void $button.replaceWith($("<span class='text-danger'>").text(errorText(result, "Not undone")));
                delete recent[data.text];
                scanFeedback("undo");
                $button.replaceWith($("<span class='text-muted'>").text("Undone"));
                reload();
            }).fail(() => $button.prop("disabled", false));
        });
        reload();
    }

    function scan(value, type, done, again) {
        const data = scanData(value, type);
        if (!again && data.assetsAssignments_status === "next" && recent[value] && Date.now() - recent[value] < REPEAT) {
            const $line = log("info", value, "was just scanned, so nothing changed.", "already");
            action($line, "Next step").one("click", function () { $(this).remove(); scan(value, type, () => {}, true); });
            return done();
        }
        sendScan(data).done(function (answer) {
            if (answer.result) {
                recent[value] = Date.now();
                succeeded(answer, data);
                return;
            }
            const error = answer.error || {};
            if (error.code === "ISLOCATION") return setScannedLocation(error.location);
            if (error.code === "PACKAGEADDED") {
                log("success", plain(error.package.packages_name), plain(error.message).replace(/^Added the package [^.]*\. /, "added. "));
                return reload();
            }
            const title = error.assets_tag ? plain(aTag(error.assets_tag)) + " " + (error.assetTypes_name || "") : value;
            let text = plain(error.message) || "is a code nobody knows";
            if (error.code === "NOTFOUND") text = "is not a known code";
            else if (error.code === "NOTASSIGNED") text = "is not on this job.";
            else if (error.code === "STATUSNOTFOUND" && data.assetsAssignments_status !== "next") text = "belongs to another business: choose Next step, or one of its statuses.";
            const $line = log("danger", title, text, error.code === "NOTFOUND" ? "unknown" : "problem", error);
            if (error.code === "NOTASSIGNED" && error.canAdd) offerAdd($line, error, data);
        }).fail(() => log("danger", value, "not processed: no connection")).always(done);
    }
    window.dispatchBarcodeScanned = function (value, type, done) { scan(value, type, done || (() => {})); };

    /** The job has no line the asset fits: offer to add it, then scan it again */
    function offerAdd($line, error, data) {
        action($line, "Add to job").one("click", function () {
            const $button = $(this).prop("disabled", true);
            post("projects/material/add.php", {projects_id: project, assets_id: error.assets_id}).done(function (added) {
                if (!added.result) {
                    $button.replaceWith($("<span class='text-danger'>").text(errorText(added, "Could not add it")));
                    return scanFeedback("problem");
                }
                // Already escaped by the server
                if ((added.response.came || []).length) toast.fire({type: "info", title: "With it: " + added.response.came.join(", "), timer: 4000});
                $button.remove();
                reload();
                sendScan(data).done(result => result.result ? succeeded(result, data, "added") : log("danger", plain(aTag(error.assets_tag)), "was added, but its status wasn't set: " + errorText(result, "")));
            }).fail(() => { $button.prop("disabled", false); scanFeedback("problem"); });
        });
    }

    function setScannedLocation(place) {
        if (place.locations_archived == 1) return void log("danger", place.locations_name, "is archived: location not changed");
        const value = "barcode:" + place.locationsBarcodes_id;
        if (!$location.find("option").filter(function () { return this.value === value; }).length) {
            let $group = $location.children("optgroup");
            if (!$group.length) $group = $("<optgroup label='Location'>").appendTo($location);
            $group.append($("<option>").val(value).attr({"data-name": place.locations_name, "data-path": place.locations_name}).text(place.locations_name));
        }
        $location.val(value).trigger("change");
        log("info", place.locations_name, "is now where scanned assets are recorded");
    }

    // Without the Scanning module: a plain field for a tag
    function typed() {
        const value = $("#dTagInput").val().trim();
        $("#dTagInput").val("").trigger("focus");
        if (value) scan(value, "UNKNOWN", () => {});
    }
    $root.on("keydown", "#dTagInput", event => { if (event.key === "Enter") { event.preventDefault(); typed(); } });
    $root.on("click", "#dTagGo", typed);

    const has = ($select, value) => $select.find("option").filter(function () { return this.value === value; }).length > 0;
    if (stored.mode && has($mode, stored.mode)) $mode.val(stored.mode);
    if (session && has($location, session)) $location.val(session);
    if ($location.length && window.limitToWarehouseLocations) limitToWarehouseLocations($location, option => parseInt($(option).data("locationid"), 10));
    $mode.on("change", () => remember({mode: $mode.val()}));
    $location.on("change", () => { try { sessionStorage.setItem(storeKey + ".location", $location.val()); } catch (e) {} });
    $root.on("click", ".dOptionsToggle", function () {
        $(this).attr("aria-expanded", $("#dOptions").toggleClass("is-open").hasClass("is-open") ? "true" : "false");
    });

    function focusScan() {
        if (window.barcodeScanner && window.barcodeScanner.Dispatch) window.barcodeScanner.Dispatch.focus();
        else if (window.matchMedia("(pointer: fine)").matches) $("#dTagInput").trigger("focus");
    }
    $(document).on("shown.bs.tab", "#nav-bar a[href='#assets-board']", focusScan);
    if (location.hash === "#assets-board") setTimeout(focusScan, 300);

    /* ---- Changing one unit, or what is ticked ---- */

    const statusesOf = owner => info.statuses[owner] || [];
    function setStatus(ids, status) {
        return post("projects/assets/setStatus.php", {"assetsAssignments_id": ids, assetsAssignments_status: status, withContents: 1});
    }
    function outcome(answer) {
        if (!answer.result) return void reload({type: "warning", title: errorText(answer, "Not changed")});
        const response = answer.response || {};
        const skipped = (response.skipped || []).length, denied = (response.denied || []).length;
        if (denied) return void reload({type: "warning", title: denied + " not changed: another business's, and you may not change them there"});
        reload(skipped ? {type: "warning", title: skipped + " not changed: failed inspection"} : {type: "success", title: "Saved"});
    }
    const failed = () => toast.fire({type: "error", title: "Not saved: no connection"});

    $root.on("show.bs.dropdown", ".dUnit .dropdown", function () {
        const $unit = $(this).closest(".dUnit"), data = $unit[0].dataset, $menu = $(this).find(".dropdown-menu").empty();
        const item = (text, cls, run) => $("<button type='button' class='dropdown-item'>").text(text).addClass(cls).on("click", run).appendTo($menu);
        const missing = data.missing === "1", writtenOff = data.writtenOff === "1", rank = Number(data.rank), id = Number(data.unit);
        if (info.status) {
            $menu.append($("<h6 class='dropdown-header'>").text("Set to"));
            statusesOf(data.owner).forEach(status => item(status.assetsAssignmentsStatus_name, "dSetStatus" + (status.assetsAssignmentsStatus_id == data.status ? " active" : ""),
                () => setStatus([id], status.assetsAssignmentsStatus_id).done(outcome).fail(failed)).attr("data-status", status.assetsAssignmentsStatus_id));
        }
        const others = [];
        if (info.checkIn && !missing && rank >= 2) others.push(["Mark missing", "dMissing", () => post("warehouse/missing.php", {"assignments[]": id, missing: 1}).done(outcome).fail(failed)]);
        if (info.checkIn && missing && !writtenOff) others.push(["Found", "dFound", () => post("warehouse/missing.php", {"assignments[]": id, missing: 0}).done(outcome).fail(failed)]);
        // The dialog is that of the table of missing units above
        if (info.checkIn && info.writeOff && missing && !writtenOff) others.push(["Write off…", "dWriteOff text-danger", () => $root.find("#dispatchAttention tr[data-assignment='" + id + "'] .needsAttentionWriteOff").trigger("click")]);
        if (info.swap && !missing && rank < 2) others.push(["Swap for another…", "dSwap", () => swap($unit)]);
        if (others.length && info.status) $menu.append("<div class='dropdown-divider'></div>");
        others.forEach(other => item(...other));
    });

    function swap($unit) {
        const $line = $unit.closest(".dLine"), id = $unit.data("unit");
        post("projects/material/units.php", {projects_id: project, projectsLines_id: $line.data("line")}).done(function (answer) {
            if (!answer.result) return void toast.fire({type: "warning", title: errorText(answer, "Not possible")});
            const free = answer.response.units.filter(unit => !unit.assetsAssignments_id && !unit.reason);
            if (!free.length) return void bootbox.alert("No other asset of this type is free for this job.");
            bootbox.prompt({
                title: "Swap " + $("<div>").text(plain(aTag($unit.attr("data-tag")))).html() + " for",
                inputType: "select",
                inputOptions: free.map(unit => ({value: String(unit.assets_id), text: plain(unit.tag) + (unit.storage ? " · " + unit.storage : "")})),
                value: String(free[0].assets_id),
                callback: function (chosen) {
                    if (!chosen) return;
                    post("projects/material/swapUnit.php", {projects_id: project, assetsAssignments_id: id, assets_id: chosen}).done(outcome).fail(failed);
                },
            });
        }).fail(failed);
    }

    function subHireSteps(id, values) {
        return post("projects/material/subHireSteps.php", Object.assign({projects_id: project, projectsSubHires_id: id}, values));
    }
    /* One of a sub-hire's three counts, by a button or typed into its box */
    function setSubCount($sub, step, value) {
        const order = ["prepared", "out", "back"];
        const now = order.map(name => Number($sub.attr("data-" + name)));
        // What is out was picked, and what is back was out
        const values = {};
        order.forEach((name, i) => values[name] = i < order.indexOf(step) ? Math.max(now[i], value) : i > order.indexOf(step) ? Math.min(now[i], value) : value);
        order.forEach(name => $sub.attr("data-" + name, values[name]).find(".dSubCount[data-step=" + name + "]").val(values[name]).each(fitCount));
        subHireSteps($sub.data("subhire"), values).done(answer => reload(answer.result ? null : {type: "warning", title: errorText(answer, "Not saved")})).fail(failed);
    }
    $root.on("click", ".dSubStep", function () {
        const $sub = $(this).closest(".dSubHire"), step = $(this).data("step");
        const value = Number($sub.attr("data-" + step)) + Number($(this).data("change"));
        if (value >= 0 && value <= Number($sub.data("quantity"))) setSubCount($sub, step, value);
    });
    function fitCount() { this.style.width = Math.max(1, this.value.length) + "ch"; } // As wide as its number
    $root.on("input", ".dSubCount", fitCount);
    function typedCount(input) {
        const $sub = $(input).closest(".dSubHire"), step = input.dataset.step, quantity = Number($sub.data("quantity"));
        const before = Number($sub.attr("data-" + step)), text = input.value.trim();
        if (text === String(before)) return;
        if (!/^\d+$/.test(text) || Number(text) > quantity) {
            input.value = before;
            fitCount.call(input);
            return void toast.fire({type: "warning", title: "Enter 0 to " + quantity});
        }
        setSubCount($sub, step, Number(text));
    }
    $root.on("focus", ".dSubCount", function () { this.select(); });
    $root.on("change focusout", ".dSubCount", function () { typedCount(this); });
    $root.on("keydown", ".dSubCount", function (event) {
        if (event.key === "Enter") { event.preventDefault(); typedCount(this); }
        if (event.key === "Escape") { this.value = $(this).closest(".dSubHire").attr("data-" + this.dataset.step); fitCount.call(this); }
    });
    $root.on("click", ".dReturned", function () {
        const $button = $(this).prop("disabled", true);
        const returned = Number($button.attr("data-returned")) ? 0 : 1;
        subHireSteps($button.data("subhire"), {returned: returned}).done(answer => reload(answer.result
            ? {type: "success", title: returned ? "Returned to the supplier" : "Not returned yet"} : {type: "warning", title: errorText(answer, "Not saved")})).fail(failed);
    });

    $root.on("click", ".dBulkStatus", function () {
        const owner = String($(this).data("owner")), id = $(this).data("status");
        const chosen = statusesOf(owner).find(status => status.assetsAssignmentsStatus_id == id);
        const step = chosen.assetsAssignmentsStatus_step;
        const byOwner = {};
        picked.forEach(unit => {
            const itsOwner = String($root.find(".dUnit[data-unit='" + unit + "']").data("owner"));
            (byOwner[itsOwner] = byOwner[itsOwner] || []).push(unit);
        });
        const requests = [];
        let left = 0;
        Object.entries(byOwner).forEach(([itsOwner, units]) => {
            // Statuses belong to a business: the others get their first of the same step
            const status = itsOwner === owner ? chosen : statusesOf(itsOwner).find(other => step && other.assetsAssignmentsStatus_step === step);
            if (status) requests.push(setStatus(units, status.assetsAssignmentsStatus_id));
            else left += units.length;
        });
        pickedSubs.forEach(sub => {
            if (!step) return void left++;
            const quantity = Number($root.find(".dSubHire[data-subhire='" + sub + "']").data("quantity"));
            requests.push(subHireSteps(sub, {prepared: RANKS[step] >= 1 ? quantity : 0, out: RANKS[step] >= 2 ? quantity : 0, back: RANKS[step] >= 3 ? quantity : 0}));
        });
        const answers = [];
        $.when(...requests.map(request => request.then(answer => answers.push(answer)))).then(function () {
            const refused = answers.filter(answer => !answer.result);
            const skipped = left + answers.reduce((sum, answer) => sum + ((answer.response || {}).skipped || []).length, 0);
            picked.clear();
            pickedSubs.clear();
            showSelection();
            reload(refused.length ? {type: "warning", title: errorText(refused[0], "Not all changed")}
                : skipped ? {type: "warning", title: skipped + " not changed"} : {type: "success", title: "Saved"});
        }, failed);
    });

    /* ---- Picking units from a list, for those without a readable barcode ---- */

    /** Where a scan would record the unit, as setLocation.php takes it. Null for no location */
    function pickedLocation() {
        const where = $location.val() || "none";
        if (where === "project" || where === "storage") return {strategy: where};
        const id = $location.find("option:selected").data("locationid");
        return id ? {strategy: "other", locations_id: id} : null;
    }

    function pick(line, assets) {
        const where = $location.length ? pickedLocation() : null;
        post("projects/assets/pickUnits.php", {projects_id: project, projectsLines_id: line, "assets_id": assets}).done(function (answer) {
            if (!answer.result) {
                reload();
                return void log("danger", "Not picked", errorText(answer, ""));
            }
            const response = answer.response;
            const done = note => { log(note ? "warning" : "success", response.tags.map(tag => plain(aTag(tag))).join(", "), "picked from the list → " + response.assetsAssignmentsStatus_name + (note ? " · " + note : "")); reload(); };
            if (!where) return done(response.warnings.map(plain).join(" "));
            post("projects/assets/setLocation.php", Object.assign({projects_id: project, "assetsAssignments_id": response.assetsAssignments_id}, where)).done(function (moved) {
                const skipped = moved.result ? moved.response.skipped : null;
                const note = response.warnings.map(plain);
                if (!skipped) note.push("no location recorded: " + errorText(moved, ""));
                else skipped.forEach(item => note.push((item.assets_tag || "") + " no location recorded: " + item.reason));
                done(note.join(" · "));
            }).fail(() => done("no location recorded: no connection"));
        }).fail(failed);
    }

    /* A dialog with a list of units to tick: a filter for long lists, and "Select all". No more new ones (not yet on
       the line) than it still wants are ticked */
    function unitDialog(options) {
        const $body = $("<div>");
        if (options.note) $("<p class='small text-muted mb-2'>").text(options.note).appendTo($body);
        const $search = $("<input type='search' class='form-control form-control-sm mb-2' placeholder='Filter…' aria-label='Filter the units'>");
        if (options.rows.length > 8) $search.appendTo($body);
        const $all = $("<input type='checkbox' class='dPickAllBox'>");
        if (options.rows.length) $("<label class='dPickAll'>").append($all, $("<span>").text("Select all")).appendTo($body);
        const $list = $("<div class='dPickList'>").appendTo($body);
        options.rows.forEach(function (unit) {
            const $row = $("<label class='dPickRow'>").toggleClass("is-disabled", !unit.usable).appendTo($list);
            $("<input type='checkbox'>").val(unit.value).prop("disabled", !unit.usable).data("new", !!unit.isNew).appendTo($row);
            unit.fill($("<span>").appendTo($row));
        });
        if (!options.rows.length) $list.text(options.empty);
        const dialog = bootbox.dialog({
            title: $("<div>").text(options.title).html(), message: $body, onEscape: true, scrollable: true,
            buttons: {
                cancel: {label: "Cancel", className: "btn-default"},
                ok: {label: options.verb, className: "btn-primary dPickConfirm", callback: function () {
                    const chosen = $list.find("input:checked").map((i, el) => Number(el.value)).get();
                    if (!chosen.length) return false;
                    options.done(chosen);
                }},
            },
        });
        const usable = () => $list.children(".dPickRow:not(.d-none):not(.is-disabled)").find("input");
        const update = function () {
            const $checked = $list.find("input:checked");
            const chosen = $checked.filter((i, el) => $(el).data("new")).length;
            $list.find("input").each(function () {
                if ($(this).data("new") && !this.checked && !$(this).closest(".dPickRow").hasClass("is-disabled")) this.disabled = chosen >= options.open;
            });
            const $shown = usable(), ticked = $shown.filter(":checked").length;
            const full = ticked > 0 && !$shown.filter(":not(:checked):not(:disabled)").length;
            $all.prop({checked: full, indeterminate: !full && ticked > 0, disabled: !$shown.length});
            dialog.find(".dPickConfirm").prop("disabled", !$checked.length).text($checked.length ? options.verb + " " + $checked.length : options.verb);
        };
        $all.on("change", function () {
            const on = this.checked, $shown = usable();
            $shown.filter((i, el) => !on || !$(el).data("new")).prop("checked", on);
            if (on) {
                let left = options.open - $list.find("input:checked").filter((i, el) => $(el).data("new")).length;
                $shown.filter((i, el) => $(el).data("new") && !el.checked).each(function () { if (left > 0) { this.checked = true; left--; } });
            }
            update();
        });
        $list.on("change", "input", update);
        $search.on("input", function () {
            const term = this.value.toLowerCase();
            $list.children(".dPickRow").each(function () { $(this).toggleClass("d-none", !$(this).text().toLowerCase().includes(term)); });
            update();
        });
        update();
    }

    $root.on("click", ".dPick", function () {
        const $line = $(this).closest(".dLine"), id = $line.data("line"), name = $line.find(".dTitle").first().text().trim();
        post("projects/assets/pickList.php", {projects_id: project, projectsLines_id: id}).done(function (answer) {
            if (!answer.result) return void toast.fire({type: "warning", title: errorText(answer, "Not possible")});
            const open = info.assign ? answer.response.open : 0;
            unitDialog({
                title: "Pick units: " + name, verb: "Pick", open: open, empty: "The business has no assets of this type.",
                note: answer.response.open
                    ? (info.assign ? answer.response.open + " still to choose." : answer.response.open + " still to choose, which you may not do.")
                    : "All are chosen: tick those you have picked.",
                rows: answer.response.units.map(unit => ({
                    value: unit.assets_id, isNew: !unit.assetsAssignments_id, usable: !unit.reason && !!(unit.assetsAssignments_id || open > 0),
                    fill: function ($text) {
                        $("<b>").text(plain(unit.tag)).appendTo($text);
                        if (unit.assetsAssignments_id && !unit.reason) $("<span class='badge badge-info ml-2'>").text("chosen for this line").appendTo($text);
                        $("<small>").text([plain(unit.location) || "no location", unit.notes ? plain(unit.notes) : ""].filter(v => v).join(" · ")).appendTo($text);
                        if (unit.reason) $("<small class='text-danger'>").text(plain(unit.reason)).appendTo($text);
                        if (unit.warning) $("<small class='text-warning'>").text(plain(unit.warning)).appendTo($text);
                    },
                })),
                done: assets => pick(id, assets),
            });
        }).fail(failed);
    });

    /* The line's units that are picked, to send them out, or those that are out, to take them back: one by one or all at once */
    function moveUnits($button, rank, step, verb) {
        const $line = $button.closest(".dLine"), name = $line.find(".dTitle").first().text().trim();
        const $units = $line.find(".dUnit[data-unit]").filter((i, el) => el.dataset.rank === rank && el.dataset.missing !== "1" && $(el).find(".dUnitMenu").length);
        const target = owner => statusesOf(owner).find(status => status.assetsAssignmentsStatus_step === step);
        unitDialog({
            title: verb + ": " + name, verb: verb, open: 0, empty: "Nothing to change.",
            rows: $units.map((i, el) => ({
                value: Number(el.dataset.unit), usable: !!target(el.dataset.owner),
                fill: function ($text) {
                    $("<b>").text(plain(aTag(el.dataset.tag))).appendTo($text);
                    const where = $(el).find(".dNote").first().text().trim();
                    if (where) $("<small>").text(where).appendTo($text);
                },
            })).get(),
            done: ids => setStatus(ids, target($units.first().attr("data-owner")).assetsAssignmentsStatus_id).done(outcome).fail(failed),
        });
    }
    $root.on("click", ".dCheckOut", function () { moveUnits($(this), "1", "out", "Check out"); });
    $root.on("click", ".dCheckIn", function () { moveUnits($(this), "2", "back", "Check in"); });

    /* ---- Recording where the ticked assets are ---- */

    const $dialog = $("#locationDispatchModal");
    const own = String($root.data("instance"));
    $("#dBulkLocation").on("click", function () {
        const owners = [...new Set([...picked].map(unit => String($root.find(".dUnit[data-unit='" + unit + "']").data("owner"))))];
        const $select = $("#locationDispatchOtherLocation").empty().append("<option value=''>Select a location…</option>");
        // Its own locations, and those of the businesses whose assets are ticked
        [own, ...owners.filter(owner => owner !== own)].forEach(owner => (info.locations[owner] || []).forEach(function (place) {
            const option = $("<option>").val(place.locations_id).text(place.locations_name).attr({"data-node": place.locations_id, "data-path": place.path});
            if (place.locations_subOf) option.attr("data-parent", place.locations_subOf);
            $select.append(option);
        }));
        $("#locationDispatchSelectionCount").text(picked.size + " asset" + (picked.size === 1 ? "" : "s") + " selected");
        $("#locationDispatchResult").empty();
        $dialog.modal("show");
    });
    $dialog.on("change", "input[name=locationStrategy]", function () { $("#locationDispatchOtherLocationGroup").toggle(this.value === "other"); });
    $("#locationDispatchConfirm").on("click", function () {
        const strategy = $dialog.find("input[name=locationStrategy]:checked").val();
        const data = {projects_id: project, strategy: strategy, "assetsAssignments_id": [...picked]};
        if (strategy === "other") {
            data.locations_id = $("#locationDispatchOtherLocation").val();
            if (!data.locations_id) return void toast.fire({type: "warning", title: "Choose a location"});
        }
        const $button = $(this).prop("disabled", true);
        post("projects/assets/setLocation.php", data).done(function (answer) {
            if (!answer.result) return void toast.fire({type: "error", title: errorText(answer, "Not saved")});
            const ok = answer.response.succeeded.length, skipped = answer.response.skipped;
            reload(skipped.length ? null : {type: "success", title: ok + " asset" + (ok === 1 ? "" : "s") + " assigned to location"});
            if (!skipped.length) return void $dialog.modal("hide");
            const $list = $("<ul class='mb-0 mt-1'>").append(skipped.map(item => $("<li>").text((item.assets_tag || "Unknown") + ": " + item.reason)));
            $("#locationDispatchResult").empty().append($("<div class='alert alert-warning mt-2'>").append($("<strong>").text(ok + " assigned, " + skipped.length + " skipped:"), $list));
        }).fail(failed).always(() => $button.prop("disabled", false));
    });

    show();
});
