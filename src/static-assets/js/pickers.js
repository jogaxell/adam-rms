/*
 * The pickers (fork): one searchable dropdown (select2) for everything that picks a record, so they all look and
 * behave the same. Markup comes from common/macros/pickers.twig, or is any <select data-picker="kind">.
 * Selects are initialised by themselves, also ones added later (modals, redrawn lists, bootbox prompts).
 * A page that needs its own options marks the select data-picker-manual and calls Pickers.init($el, options).
 * See docs/ui-pickers.md.
 */
(function ($) {
    "use strict";
    if (!$.fn.select2) return;

    function api(path) { return (window.PICKERS_ROOT || "") + "/api/" + path; }
    function join(parts) { return parts.filter(Boolean).join(" · "); }
    function named(name, maker) { return name + (maker ? " (" + maker + ")" : ""); }
    function assetItem(item) {
        var tag = window.aTag ? window.aTag(item.assets_tag) : item.assets_tag;
        return {id: item.assets_id, text: tag + " | " + named(item.assetTypes_name, item.manufacturers_name), secondary: item.assetCategories_name};
    }
    function userItem(item) {
        return {id: item.users_userid, text: item.users_name1 + " " + item.users_name2, secondary: item.userInstances_label || item.users_email};
    }

    // Where searching pickers get their choices: the endpoint, and how one of its rows is shown
    var sources = {
        assetType: {url: "assets/searchType.php", item: function (row) { return {id: row.assetTypes_id, text: named(row.assetTypes_name, row.manufacturers_name), secondary: row.assetCategories_name}; }},
        asset: {url: "assets/searchAssets.php", item: assetItem},
        maintenanceAsset: {url: "maintenance/searchAsset.php", item: assetItem, delay: 200},
        barcodeAsset: {url: "barcodes/searchAsset.php", item: assetItem},
        user: {url: "maintenance/searchUser.php", item: userItem},
        userByEmail: {url: "instances/searchUser.php", item: userItem},
        crew: {url: "projects/crew/searchUser.php", item: userItem},
        manufacturer: {url: "manufacturer/search.php", item: function (row) { return {id: row.manufacturers_id, text: row.manufacturers_name}; }, delay: 250},
        category: {url: "categories/search.php", item: function (row) { return {id: row.assetCategories_id, text: row.assetCategories_name, group: row.assetCategoriesGroups_name}; }, delay: 250},
        materialJob: {url: "projects/material/searchJobs.php", item: function (row) { return {id: row.projects_id, text: row.number + " " + row.projects_name, secondary: row.secondary}; }},
        business: {url: "instances/list.php", item: function (row) { return {id: row.instances_id, text: row.instances_name}; }}
    };

    // Categories come under their group
    function grouped(items) {
        var results = [], groups = {};
        items.forEach(function (item) {
            if (!item.group) return results.push(item);
            if (!groups[item.group]) results.push(groups[item.group] = {text: item.group, children: []});
            groups[item.group].children.push(item);
        });
        return results;
    }

    /*
     * options for search pickers: url (added to the endpoint's), params() (more to send), accept(row) (rows to keep),
     * extra (items always listed last), item(row)
     */
    function ajax(source, options) {
        return {
            url: api(source.url) + (options.url || ""), type: "POST", dataType: "json", delay: source.delay || 150,
            data: function (params) { return $.extend({term: params.term || ""}, options.params ? options.params() : {}); },
            processResults: function (data) {
                var rows = (data && data.result && data.response) ? data.response : [];
                if (options.accept) rows = rows.filter(options.accept);
                return {results: grouped(rows.map(options.item || source.item)).concat(options.extra || [])};
            }
        };
    }

    function data(item, key) { return item.element ? item.element.getAttribute("data-" + key) : undefined; }
    function secondaryOf(item) { return item.secondary || data(item, "secondary") || ""; }
    function groupOf(item) {
        if (item.group) return item.group;
        return item.element && item.element.parentNode && item.element.parentNode.tagName === "OPTGROUP" ? item.element.parentNode.label : "";
    }
    // "Parent › Child" for sub-locations, "Group › Category" for categories
    function pathOf(item) {
        var group = groupOf(item);
        return data(item, "path") || (group ? group + " › " + item.text : item.text);
    }
    // How many of the location's parents are in the list above it (a filtered list may leave some out)
    function depthOf(item) {
        if (!data(item, "parent")) return 0;
        var $select = $(item.element).closest("select"), parent = data(item, "parent"), depth = 0;
        while (parent && depth < 50) {
            var $parent = $select.find("option[data-node='" + parseInt(parent, 10) + "']").first();
            if (!$parent.length) break;
            depth++;
            parent = $parent.attr("data-parent");
        }
        return depth;
    }

    // Words typed are looked for in the name, its parents or group, and the second line
    function matcher(state) {
        return function match(params, item) {
            var term = $.trim(params.term || "").toLowerCase();
            state.term = term;
            if (!term) return item;
            if (item.children) {
                var children = item.children.map(function (child) { return match(params, child); }).filter(Boolean);
                return children.length ? $.extend({}, item, {children: children}) : null;
            }
            var haystack = (pathOf(item) + " " + secondaryOf(item)).toLowerCase();
            return term.split(/\s+/).every(function (word) { return haystack.indexOf(word) !== -1; }) ? item : null;
        };
    }

    function result(state) {
        return function (item) {
            if (item.loading || item.children || item.id === undefined) return item.text;
            var searching = !!state.term, depth = searching ? 0 : depthOf(item);
            var $row = $('<span class="picker-result"></span>');
            if (depth) $row.css("padding-left", (depth * 1.25) + "em");
            var $main = $('<span class="picker-main"></span>').appendTo($row);
            if (depth) $('<span class="picker-arrow" aria-hidden="true">↳ </span>').appendTo($main);
            // Searching takes a sub-location out of its place, so it says whose it is
            $main.append(document.createTextNode(searching && data(item, "path") ? data(item, "path") : item.text));
            if (secondaryOf(item)) $('<span class="picker-secondary text-muted"></span>').text(secondaryOf(item)).appendTo($row);
            return $row;
        };
    }

    /**
     * Turns a select into a picker. options: allowClear (false to leave out the clear button),
     * create ({label, save(name, done(id, savedName), failed())} for "＋ Create ..." entries), url/params/accept/extra/item
     * (searching pickers), select2 (anything else select2 takes).
     */
    function init(element, options) {
        return $(element).each(function () {
            var $select = $(this), o = options || {};
            if ($select.hasClass("select2-hidden-accessible")) return;
            var kind = $select.attr("data-picker"), source = sources[$select.attr("data-source")];
            var multiple = $select.prop("multiple"), state = {term: ""};
            var $empty = $select.children("option[value='']").first();
            var placeholder = $select.attr("data-placeholder") || ($empty.length ? $empty.text() : "");
            var $modal = $select.closest(".modal");
            var settings = {
                theme: "bootstrap4",
                width: "100%",
                minimumResultsForSearch: kind === "choice" ? Infinity : 0,
                templateResult: result(state),
                templateSelection: function (item) { return item.id && item.element ? (data(item, "path") || groupOf(item)) ? pathOf(item) : item.text : item.text; },
                language: {noResults: function () { return "Nothing found"; }}
            };
            // Inside a modal the list has to be part of it, or the search box can't be typed in
            if ($modal.length) settings.dropdownParent = $modal.find(".modal-content").first();
            if (placeholder) settings.placeholder = placeholder;
            if (!multiple && !$select.prop("required") && o.allowClear !== false && ($empty.length || (source && placeholder && o.allowClear))) settings.allowClear = true;
            if (source) {
                settings.ajax = ajax(source, o);
                settings.minimumInputLength = $select.data("minimum") || 0;
            } else settings.matcher = matcher(state);
            if (o.create) {
                settings.tags = true;
                settings.createTag = function (params) {
                    var term = $.trim(params.term || "");
                    state.term = term.toLowerCase();
                    return term === "" ? null : {id: "new:" + term, text: "＋ Create " + o.create.label + " \"" + term + "\"", newName: term};
                };
            }
            $.extend(settings, o.select2 || {});
            $select.select2(settings);
            // Named for screen readers after the select's own label
            var label = $select.attr("aria-label") || (this.id && $("label[for='" + this.id + "']").first().text().trim()) || placeholder;
            if (label) $select.next(".select2").find(".select2-selection").attr("aria-label", label).removeAttr("aria-labelledby");
            $select.next(".select2").addClass("picker");

            if (o.create) $select.on("select2:select.pickerCreate", function (event) {
                if (!event.params.data.newName) return;
                var name = event.params.data.newName;
                function drop() { $select.find("option[value='" + $.escapeSelector("new:" + name) + "']").remove(); }
                $select.prop("disabled", true);
                o.create.save(name, function (id, saved) {
                    drop();
                    $select.append(new Option(saved || name, id, true, true)).prop("disabled", false).trigger("change");
                }, function () {
                    drop();
                    $select.val("").prop("disabled", false).trigger("change");
                });
            });
        });
    }

    function destroy(element) {
        return $(element).each(function () {
            if ($(this).hasClass("select2-hidden-accessible")) $(this).off(".pickerCreate").select2("destroy");
        });
    }

    var automatic = "select[data-picker]:not([data-picker-manual])";
    function scan(root) {
        $(root).find(automatic).addBack(automatic).each(function () { init(this); });
    }

    // Setting a picker's value from a script also redraws what it shows
    var val = $.fn.val;
    $.fn.val = function () {
        var returned = val.apply(this, arguments);
        if (arguments.length) this.filter("select[data-picker].select2-hidden-accessible").trigger("change.select2");
        return returned;
    };
    $(document).on("reset", "form", function () {
        var $form = $(this);
        setTimeout(function () { $form.find("select[data-picker].select2-hidden-accessible").trigger("change.select2"); }, 0);
    });
    // Opening with the keyboard or mouse puts the cursor in the search box
    $(document).on("select2:open", "select[data-picker]", function () {
        var field = document.querySelector(".select2-container--open .select2-search__field");
        if (field) field.focus();
    });
    // bootbox's select prompts are pickers too
    $(document).on("shown.bs.modal", ".bootbox", function () {
        var $select = $(this).find("select.bootbox-input-select");
        if ($select.length) init($select.attr("data-picker", "prompt"));
    });

    /**
     * The date and time box (daterangepicker) as the job and search forms use it: a from - to range, or one moment with
     * singleDatePicker. options: anything daterangepicker takes, and onApply(picker), fill (false to leave the box
     * alone on Apply), clearable (Cancel empties the box), onClear().
     */
    function dateTime(element, options) {
        var o = options || {};
        var $input = $(element);
        // Shown and typed in the user's format (dates.js); callers send picker.startDate.format(Dates.SERVER)
        $input.daterangepicker($.extend(true, {timePicker: true, timePicker24Hour: !Dates.hour12, timePickerIncrement: 15, autoUpdateInput: false,
            locale: {format: Dates.dateTimeFormat, firstDay: 1}}, o));
        // An empty box of a job opens at the job's time rather than today
        if (o.around && !o.startDate) $input.on("show.daterangepicker", function (event, picker) {
            if ($input.val()) return;
            picker.setStartDate(moment(o.around));
            picker.setEndDate(moment(o.around));
            picker.updateView();
            picker.updateCalendars();
        });
        $input.on("apply.daterangepicker", function (event, picker) {
            var chosen = picker.locale.format;
            if (o.fill !== false) $input.val(picker.startDate.format(chosen) + (picker.singleDatePicker ? "" : " - " + picker.endDate.format(chosen)));
            if (o.onApply) o.onApply(picker);
        });
        if (o.clearable) $input.on("cancel.daterangepicker", function () {
            $input.val("");
            if (o.onClear) o.onClear();
        });
        return $input;
    }

    window.Pickers = {init: init, destroy: destroy, scan: scan, sources: sources, dateTime: dateTime};

    $(function () {
        scan(document.body);
        new MutationObserver(function (mutations) {
            mutations.forEach(function (mutation) {
                mutation.addedNodes.forEach(function (node) {
                    // select2's own markup is skipped; anything else may bring selects with it
                    if (node.nodeType === 1 && !node.classList.contains("select2-container") && node.isConnected) scan(node);
                });
            });
        }).observe(document.body, {childList: true, subtree: true});
    });
})(jQuery);
