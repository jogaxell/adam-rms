/*
 * The dashboard's edit mode: move cards (drag, or the arrow buttons), resize, hide, add, set up and reset them.
 * state is the saved layout ([{id, size, hidden, settings}]), catalogue the cards this user can have.
 */
function dashboardEditor(state, catalogue) {
    var $grid = $("#dashboard");
    var saving = false, waiting = null;

    function entry(id) { return state.filter(function (card) { return card.id === id; })[0]; }
    function esc(text) { return $("<div>").text(text).html(); }

    // The order on screen first, then the hidden cards
    function reorder() {
        var shown = $grid.children(".dashCard").map(function () { return entry($(this).data("card")); }).get();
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

    function addMenu() {
        var hidden = state.filter(function (card) { return card.hidden; });
        var html = hidden.map(function (card) {
            var info = catalogue[card.id];
            return '<button type="button" class="dropdown-item dashAddCard" data-card="' + card.id + '"><i class="' + info.icon + ' fa-fw mr-2"></i>' + esc(info.title) + '<span class="d-block small dashMuted text-wrap">' + esc(info.description) + '</span></button>';
        }).join("");
        $("#dashAddMenu").html(html || '<span class="dropdown-item-text small">Every card is on the dashboard.</span>');
        $("#dashEmpty").toggle($grid.children(".dashCard").length === 0);
    }

    function arrows() {
        var $cards = $grid.children(".dashCard");
        $cards.find(".dashMove").prop("disabled", false);
        $cards.first().find(".dashMove[data-move='-1']").prop("disabled", true);
        $cards.last().find(".dashMove[data-move='1']").prop("disabled", true);
    }
    // Calendars measure themselves again when the window changes
    function resized() { window.dispatchEvent(new Event("resize")); }

    function editing(on) {
        $("body").toggleClass("dashEditing", on);
        $grid.children(".dashCard").attr("draggable", on ? "true" : null);
        if (!on && location.hash === "#edit") history.replaceState(null, "", location.pathname + location.search);
        arrows();
        resized();
    }

    function settingsForm(card) {
        var info = catalogue[card.id];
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
    function settingsValues(card, $form) {
        var values = {};
        $.each(catalogue[card.id].settings, function (name, setting) {
            if (setting.type === "check") values[name] = $form.find("[name='" + name + "']").is(":checked");
            else if (setting.type === "select") values[name] = $form.find("[name='" + name + "']").val();
            else values[name] = $form.find("[data-multi='" + name + "'] input:checked").map(function () { return this.value; }).get();
        });
        return values;
    }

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
        entry($card.data("card")).size = this.value;
        resized();
        save();
    });
    $grid.on("click", ".dashHide", function () {
        var $card = $(this).closest(".dashCard");
        entry($card.data("card")).hidden = true;
        $card.remove();
        reorder();
        addMenu();
        arrows();
        save();
    });
    $("#dashAddMenu").on("click", ".dashAddCard", function () {
        var card = entry($(this).data("card"));
        card.hidden = false;
        state = state.filter(function (other) { return other !== card; });
        var firstHidden = 0;
        while (firstHidden < state.length && !state[firstHidden].hidden) firstHidden++;
        state.splice(firstHidden, 0, card);
        saveAndReload();
    });
    $grid.on("click", ".dashSettings", function () {
        var card = entry($(this).closest(".dashCard").data("card"));
        var $form = settingsForm(card);
        bootbox.dialog({
            title: esc(catalogue[card.id].title),
            message: $form,
            onEscape: true,
            buttons: {
                cancel: {label: "Cancel", className: "btn-default"},
                confirm: {label: "Save", className: "btn-primary", callback: function () {
                    card.settings = settingsValues(card, $form);
                    saveAndReload();
                }}
            }
        });
    });

    // Drag and drop (mouse; touch screens use the arrow buttons)
    var dragged = null, before = "";
    function order() { return $grid.children(".dashCard").map(function () { return $(this).data("card"); }).get().join(); }
    $grid.on("dragstart", ".dashCard", function (event) {
        if (!$("body").hasClass("dashEditing")) return;
        dragged = this;
        before = order();
        event.originalEvent.dataTransfer.effectAllowed = "move";
        event.originalEvent.dataTransfer.setData("text/plain", $(this).data("card"));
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

    addMenu();
    if (location.hash === "#edit") editing(true);
}
