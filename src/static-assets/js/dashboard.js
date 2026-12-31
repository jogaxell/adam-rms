/*
 * The dashboard's edit mode: move cards (drag, or the arrow buttons), resize, hide, add, set up and reset them.
 * state is the saved layout ([{key, id, size, hidden, settings}]), catalogue the cards this user can have. A card's
 * "key" tells apart cards of one kind (its "id"). "At a glance" lists its tiles in settings.tiles ([{id, settings}]).
 */
function dashboardEditor(state, catalogue) {
    var $grid = $("#dashboard");
    var saving = false, waiting = null;

    function entry(key) { return state.filter(function (card) { return card.key === key; })[0]; }
    function entryOf(element) { return entry($(element).closest(".dashCard").data("key")); }
    function ofKind(id) { return state.filter(function (card) { return card.id === id; }); }
    function newKey(id) {
        var key = id;
        for (var n = 2; entry(key); n++) key = id + "-" + n;
        return key;
    }
    function esc(text) { return $("<div>").text(text).html(); }

    // The order on screen first, then the hidden cards
    function reorder() {
        var shown = $grid.children(".dashCard").map(function () { return entry($(this).data("key")); }).get();
        state = shown.concat(state.filter(function (card) { return shown.indexOf(card) < 0; }));
    }

    // One save at a time, always ending with the latest layout
    function save(done) {
        if (saving) { waiting = done || function () {}; return; }
        saving = true;
        $grid.attr("data-saving", "true");
        ajaxcall("dashboard/layout.php", {cards: JSON.stringify(state)}, function () {
            saving = false;
            if (waiting) {
                var next = waiting;
                waiting = null;
                save(function () { if (done) done(); next(); });
                return;
            }
            $grid.removeAttr("data-saving");
            if (done) done();
        });
    }
    function saveAndReload() {
        save(function () {
            history.replaceState(null, "", location.pathname + location.search + "#edit");
            location.reload();
        });
    }

    function menuItem(classes, info) {
        return '<button type="button" class="dropdown-item ' + classes + '" data-add="' + info.id + '"><i class="' + info.icon + ' fa-fw mr-2"></i>' + esc(info.title) + '<span class="d-block small dashMuted text-wrap">' + esc(info.description) + '</span></button>';
    }
    // Every kind of card can be added, also one that is there already
    function addMenu() {
        $("#dashAddMenu").html($.map(catalogue, function (info) { return menuItem("dashAddCard", info); }).join(""));
        $("#dashEmpty").toggle($grid.children(".dashCard").length === 0);
    }
    // Each tile once per card
    function tileMenus() {
        $grid.find(".dashTileMenu").each(function () {
            var chosen = entryOf(this).settings.tiles.map(function (tile) { return tile.id; });
            var html = $.map(catalogue.glance.tiles, function (info) { return chosen.indexOf(info.id) < 0 ? menuItem("dashAddTile", info) : null; }).join("");
            $(this).html(html || '<span class="dropdown-item-text small">Every tile is on this card.</span>');
        });
    }

    function arrows() {
        var $cards = $grid.children(".dashCard");
        $cards.find(".dashMove").prop("disabled", false);
        $cards.first().find(".dashMove[data-move='-1']").prop("disabled", true);
        $cards.last().find(".dashMove[data-move='1']").prop("disabled", true);
        $grid.find(".dashTileMove").prop("disabled", false);
        $grid.find(".dashTiles").each(function () {
            var $tiles = $(this).children(".dashTile");
            $tiles.first().find(".dashTileMove[data-move='-1']").prop("disabled", true);
            $tiles.last().find(".dashTileMove[data-move='1']").prop("disabled", true);
        });
    }
    // Calendars measure themselves again when the window changes
    function resized() { window.dispatchEvent(new Event("resize")); }

    function editing(on) {
        $("body").toggleClass("dashEditing", on);
        $grid.children(".dashCard").attr("draggable", on ? "true" : null);
        $grid.find(".dashTile").attr("draggable", on ? "true" : null);
        if (on) closeLists($grid);
        if (!on && location.hash === "#edit") history.replaceState(null, "", location.pathname + location.search);
        arrows();
        resized();
    }

    // The dialog for a card's or a tile's settings; "info" is its catalogue entry
    function settingsForm(card, info) {
        var $form = $('<form class="dashSettingsForm">');
        $.each(info.settings, function (name, setting) {
            var value = card.settings[name] !== undefined ? card.settings[name] : setting.default;
            var id = "dashSetting-" + name;
            var $group = $('<div class="form-group">').appendTo($form);
            if (setting.type === "check") {
                var $check = $('<div class="custom-control custom-checkbox">').appendTo($group);
                $('<input type="checkbox" class="custom-control-input">').attr({id: id, name: name}).prop("checked", !!value).appendTo($check);
                $('<label class="custom-control-label">').attr("for", id).text(setting.label).appendTo($check);
                return;
            }
            $("<label>").attr("for", id).text(setting.label).appendTo($group);
            if (setting.type === "select") {
                var $select = $('<select class="custom-select">').attr({id: id, name: name}).appendTo($group);
                setting.options.forEach(function (option) { $("<option>").val(option[0]).text(option[1]).appendTo($select); });
                $select.val(String(value));
                return;
            }
            var $list = $('<div class="dashScroll">').attr("data-multi", name).appendTo($group);
            setting.options.forEach(function (option, index) {
                var $check = $('<div class="custom-control custom-checkbox">').appendTo($list);
                $('<input type="checkbox" class="custom-control-input">').attr({id: id + "-" + index, value: option[0]}).prop("checked", value.indexOf(option[0]) >= 0).appendTo($check);
                $('<label class="custom-control-label">').attr("for", id + "-" + index).text(option[1]).appendTo($check);
            });
        });
        return $form;
    }
    function settingsValues(info, $form) {
        var values = {};
        $.each(info.settings, function (name, setting) {
            if (setting.type === "check") values[name] = $form.find("[name='" + name + "']").is(":checked");
            else if (setting.type === "select") values[name] = $form.find("[name='" + name + "']").val();
            else values[name] = $form.find("[data-multi='" + name + "'] input:checked").map(function () { return this.value; }).get();
        });
        return values;
    }
    function settingsDialog(card, info) {
        var $form = settingsForm(card, info);
        bootbox.dialog({
            title: esc(info.title),
            message: $form,
            onEscape: true,
            buttons: {
                cancel: {label: "Cancel", className: "btn-default"},
                confirm: {label: "Save", className: "btn-primary", callback: function () {
                    // A card's tiles aren't in the dialog and stay as they are
                    card.settings = $.extend({}, card.settings, settingsValues(info, $form));
                    saveAndReload();
                }}
            }
        });
    }

    // The jobs behind a tile, opened and closed below its card's tiles
    function closeLists($within) {
        $within.find(".riderList").hide();
        $within.find("button.rider").removeClass("is-open").attr("aria-expanded", "false");
    }
    $grid.on("click", "button.rider", function () {
        var $card = $(this).closest(".dashCard"), $list = $card.find(".riderList[data-list='" + $(this).data("rider") + "']");
        var open = !$list.is(":visible");
        closeLists($card);
        if (open) { $list.show(); $(this).addClass("is-open").attr("aria-expanded", "true"); }
    });
    $grid.on("click", ".riderClose", function () { closeLists($(this).closest(".dashCard")); });
    $grid.on("click", "a.rider", function (event) { if ($("body").hasClass("dashEditing")) event.preventDefault(); });

    // The tiles on screen are the card's, in this order
    function reorderTiles($card) {
        var card = entryOf($card);
        card.settings.tiles = $card.find(".dashTiles > .dashTile").map(function () {
            var id = $(this).data("tile");
            return card.settings.tiles.filter(function (tile) { return tile.id === id; })[0];
        }).get();
    }
    $grid.on("click", ".dashTileMove", function () {
        var $tile = $(this).closest(".dashTile"), up = $(this).data("move") < 0;
        var $other = up ? $tile.prev(".dashTile") : $tile.next(".dashTile");
        if (!$other.length) return;
        if (up) $other.insertAfter($tile); else $other.insertBefore($tile);
        reorderTiles($tile.closest(".dashCard"));
        arrows();
        save();
    });
    $grid.on("click", ".dashTileRemove", function () {
        var $tile = $(this).closest(".dashTile"), $card = $tile.closest(".dashCard");
        $card.find(".riderList[data-list='" + $tile.data("tile") + "']").remove();
        $tile.remove();
        reorderTiles($card);
        tileMenus();
        arrows();
        save();
    });
    $grid.on("click", ".dashAddTile", function () {
        entryOf(this).settings.tiles.push({id: $(this).data("add"), settings: {}});
        saveAndReload();
    });
    $grid.on("click", ".dashTileSettings", function () {
        var id = $(this).closest(".dashTile").data("tile");
        var tile = entryOf(this).settings.tiles.filter(function (other) { return other.id === id; })[0];
        settingsDialog(tile, catalogue.glance.tiles[id]);
    });

    $("#dashEdit").on("click", function () { editing(true); });
    $("#dashDone").on("click", function () { editing(false); });
    $("#dashReset").on("click", function () {
        bootbox.confirm("Go back to the default dashboard for your role? Your arrangement and card settings here are lost.", function (yes) {
            if (!yes) return;
            ajaxcall("dashboard/layout.php", {reset: 1}, function () {
                history.replaceState(null, "", location.pathname + location.search + "#edit");
                location.reload();
            });
        });
    });
    $grid.on("click", ".dashMove", function () {
        var $card = $(this).closest(".dashCard"), up = $(this).data("move") < 0;
        var $other = up ? $card.prev(".dashCard") : $card.next(".dashCard");
        if (!$other.length) return;
        // Move the neighbour rather than this card, so a calendar in it isn't what loses focus
        if (up) $other.insertAfter($card); else $other.insertBefore($card);
        reorder();
        arrows();
        this.scrollIntoView({block: "nearest"});
        save();
    });
    $grid.on("change", ".dashSize", function () {
        var $card = $(this).closest(".dashCard");
        $card.removeClass("size-s size-m size-l").addClass("size-" + this.value);
        entryOf($card).size = this.value;
        resized();
        save();
    });
    $grid.on("click", ".dashHide", function () {
        var $card = $(this).closest(".dashCard"), card = entryOf($card);
        // The last of its kind stays in the layout, hidden, so that adding it again brings its settings back
        if (ofKind(card.id).filter(function (other) { return !other.hidden; }).length > 1) state.splice(state.indexOf(card), 1);
        else card.hidden = true;
        $card.remove();
        reorder();
        addMenu();
        arrows();
        save();
    });
    $("#dashAddMenu").on("click", ".dashAddCard", function () {
        var id = $(this).data("add");
        var card = ofKind(id).filter(function (other) { return other.hidden; })[0];
        if (card) state.splice(state.indexOf(card), 1);
        else card = {key: newKey(id), id: id, size: catalogue[id].size, settings: {}};
        card.hidden = false;
        var firstHidden = 0;
        while (firstHidden < state.length && !state[firstHidden].hidden) firstHidden++;
        state.splice(firstHidden, 0, card);
        saveAndReload();
    });
    $grid.on("click", ".dashSettings", function () {
        var card = entryOf(this);
        settingsDialog(card, catalogue[card.id]);
    });

    // Drag and drop (mouse; touch screens use the arrow buttons)
    var dragged = null, before = "";
    function order() { return $grid.children(".dashCard").map(function () { return $(this).data("key"); }).get().join(); }
    $grid.on("dragstart", ".dashCard", function (event) {
        if (!$("body").hasClass("dashEditing")) return;
        dragged = this;
        before = order();
        event.originalEvent.dataTransfer.effectAllowed = "move";
        event.originalEvent.dataTransfer.setData("text/plain", $(this).data("key"));
        $(this).addClass("dashDragging");
    });
    $grid.on("dragover", function (event) {
        if (!dragged) return;
        event.preventDefault();
        var target = $(event.target).closest(".dashCard")[0];
        if (!target || target === dragged) return;
        // Past the other card's middle goes after it; by side for cards sharing a row, else by height
        var box = target.getBoundingClientRect();
        var sameRow = Math.abs(dragged.getBoundingClientRect().top - box.top) < 20;
        var after = sameRow ? event.originalEvent.clientX > box.left + box.width / 2 : event.originalEvent.clientY > box.top + box.height / 2;
        var $cards = $grid.children(".dashCard");
        if ((after && $cards.index(dragged) === $cards.index(target) + 1) || (!after && $cards.index(dragged) === $cards.index(target) - 1)) return;
        if (after) $(dragged).insertAfter(target); else $(dragged).insertBefore(target);
    });
    $grid.on("drop", function (event) { event.preventDefault(); });
    $grid.on("dragend", ".dashCard", function () {
        $(this).removeClass("dashDragging");
        dragged = null;
        if (order() === before) return;
        reorder();
        arrows();
        resized();
        save();
    });

    // Tiles are dragged within their own card; the card itself doesn't come along
    var draggedTile = null, tilesBefore = "";
    function tileOrder(tile) { return $(tile).parent().children(".dashTile").map(function () { return $(this).data("tile"); }).get().join(); }
    $grid.on("dragstart", ".dashTile", function (event) {
        if (!$("body").hasClass("dashEditing")) return;
        event.stopPropagation();
        draggedTile = this;
        tilesBefore = tileOrder(this);
        event.originalEvent.dataTransfer.effectAllowed = "move";
        event.originalEvent.dataTransfer.setData("text/plain", $(this).data("tile"));
        $(this).addClass("dashDragging");
    });
    $grid.on("dragover", ".dashTiles", function (event) {
        if (!draggedTile || this !== draggedTile.parentNode) return;
        event.preventDefault();
        var target = $(event.target).closest(".dashTile")[0];
        if (!target || target === draggedTile) return;
        var box = target.getBoundingClientRect();
        var sameRow = Math.abs(draggedTile.getBoundingClientRect().top - box.top) < 20;
        var after = sameRow ? event.originalEvent.clientX > box.left + box.width / 2 : event.originalEvent.clientY > box.top + box.height / 2;
        if (after) { if (target.nextElementSibling !== draggedTile) $(draggedTile).insertAfter(target); }
        else if (target.previousElementSibling !== draggedTile) $(draggedTile).insertBefore(target);
    });
    $grid.on("dragend", ".dashTile", function (event) {
        event.stopPropagation();
        $(this).removeClass("dashDragging");
        draggedTile = null;
        if (tileOrder(this) === tilesBefore) return;
        reorderTiles($(this).closest(".dashCard"));
        arrows();
        save();
    });

    addMenu();
    if (catalogue.glance) tileMenus();
    if (location.hash === "#edit") editing(true);
}
