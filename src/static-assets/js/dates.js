/**
 * Dates and times in the user's chosen format (fork; window.DATE_PREFS, set on the Account page). Only what is shown and
 * typed follows it: values sent to the server keep their machine formats. The server's half is common/libs/bCMS/dateFormat.php
 *
 * Native date and date-time inputs can't be told a format - the browser's language decides - so each one is given a text
 * box with the daterangepicker in front of it. The input itself stays, hidden, with its name, id and value in ISO form,
 * so the page's scripts and forms keep working with it (add data-native to leave one alone).
 */
(function ($) {
    var preferences = window.DATE_PREFS || {date: "DD.MM.YYYY", time: "24"};
    var dateFormat = preferences.date;
    var hour12 = preferences.time === "12";
    var timeFormat = hour12 ? "h:mm a" : "HH:mm";
    var dayMonthFormat = {"DD.MM.YYYY": "DD.MM.", "DD/MM/YYYY": "DD/MM", "MM/DD/YYYY": "MM/DD", "YYYY-MM-DD": "MM-DD"}[dateFormat];
    var SERVER = "DD MMM YYYY hh:mm A"; // What the date and time boxes have always sent

    // Takes a moment, a Date, or a date as the database and the API write it. Null for none
    function read(value) {
        if (value === null || value === undefined || value === "") return null;
        var moment_ = moment(value);
        return moment_.isValid() ? moment_ : null;
    }
    function writer(format) {
        return function (value, weekday) {
            var moment_ = read(value);
            return moment_ ? moment_.format((weekday ? "ddd " : "") + format) : "";
        };
    }

    var Dates = {
        preferences: preferences,
        dateFormat: dateFormat,
        timeFormat: timeFormat,
        dateTimeFormat: dateFormat + " " + timeFormat,
        hour12: hour12,
        SERVER: SERVER,
        date: writer(dateFormat),
        dayMonth: writer(dayMonthFormat),
        time: writer(timeFormat),
        dateTime: writer(dateFormat + " " + timeFormat),
        dayMonthTime: writer(dayMonthFormat + " " + timeFormat),
        /** What the user typed or picked (in their format), in the format the server takes. Unreadable text is passed on */
        toServer: function (text, format) {
            var moment_ = moment(text, Dates.dateTimeFormat);
            return text && moment_.isValid() ? moment_.format(format || SERVER) : text;
        },
        /** The same for a "from - to" box */
        rangeToServer: function (text) {
            return $.map(String(text).split(" - "), function (part) { return Dates.toServer(part); }).join(" - ");
        },
        /** FullCalendar options with the user's clock and date order added */
        calendar: function (options) {
            var clock = {hour: hour12 ? "numeric" : "2-digit", minute: "2-digit", hour12: hour12};
            var headers = {dayHeaderContent: function (arg) { return Dates.dayMonth(moment(arg.date), true); }};
            return $.extend(true, {
                firstDay: 1,
                eventTimeFormat: clock,
                slotLabelFormat: clock,
                // Month names and their order follow the date format
                locale: dateFormat === "MM/DD/YYYY" ? "en" : {code: "en-gb"},
                views: {timeGridWeek: headers, timeGridDay: headers, listWeek: {listDaySideFormat: {day: "numeric", month: "short", year: "numeric"}}}
            }, options);
        }
    };
    window.Dates = Dates;

    /* Native date inputs */
    var nativeValue = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, "value");
    var SELECTOR = "input[type=date]:not([data-native]), input[type=datetime-local]:not([data-native])";

    function upgrade(input) {
        if (input.datesShown) return;
        var $input = $(input);
        $input.next(".datesShown").remove(); // A copied row brings the copy's box along, without its behaviour
        var withTime = input.getAttribute("type") === "datetime-local";
        var machine = withTime ? "YYYY-MM-DDTHH:mm" : "YYYY-MM-DD";
        var shownFormat = withTime ? Dates.dateTimeFormat : dateFormat;
        var $shown = $("<input>").attr({type: "text", autocomplete: "off", placeholder: shownFormat});
        if (input.id) $shown.attr("id", input.id + "Shown");
        var label = input.getAttribute("aria-label") || $.trim($(input.labels).first().text());
        if (label) $shown.attr("aria-label", label);
        input.datesShown = $shown[0];

        function value() { return nativeValue.get.call(input); }
        function show() {
            var moment_ = value() ? moment(value(), machine) : null;
            $shown.val(moment_ && moment_.isValid() ? moment_.format(shownFormat) : "");
        }
        function mirror() {
            var classes = input.className.replace(/\bdatesMachine\b/, "");
            $shown.attr("class", classes + " datesShown").attr("style", input.getAttribute("style") || null)
                .prop({disabled: input.disabled, readOnly: input.readOnly});
        }
        function set(text) {
            if (text === value()) return show();
            nativeValue.set.call(input, text);
            show();
            input.dispatchEvent(new Event("input", {bubbles: true}));
            input.dispatchEvent(new Event("change", {bubbles: true}));
        }
        // Scripts set the input's value as before; the box in front follows
        Object.defineProperty(input, "value", {
            configurable: true,
            get: value,
            set: function (text) { nativeValue.set.call(input, text); show(); }
        });
        mirror();
        $input.addClass("datesMachine").attr({tabindex: -1, "aria-hidden": "true"}).after($shown);
        show();

        $shown.daterangepicker({
            singleDatePicker: true, showDropdowns: true, autoUpdateInput: false, autoApply: !withTime,
            timePicker: withTime, timePicker24Hour: !hour12, timePickerIncrement: 1,
            parentEl: $input.closest(".modal").length ? $input.closest(".modal") : "body",
            locale: {format: shownFormat, firstDay: 1, cancelLabel: input.required ? "Cancel" : "Clear"}
        });
        var picker = $shown.data("daterangepicker");
        $shown.on("show.daterangepicker", function () {
            picker.minDate = input.min ? moment(input.min, machine) : false;
            picker.maxDate = input.max ? moment(input.max, machine) : false;
            var current = value() ? moment(value(), machine) : moment().startOf("hour");
            picker.setStartDate(current);
            picker.setEndDate(current);
            picker.updateView();
            picker.updateCalendars();
        }).on("apply.daterangepicker", function () {
            set(picker.startDate.format(machine));
        }).on("cancel.daterangepicker", function () {
            if (!input.required) set("");
        }).on("change", function (event) {
            event.stopPropagation(); // The input behind reports the change
            var text = $.trim($shown.val());
            var moment_ = moment(text, shownFormat);
            set(text && moment_.isValid() ? moment_.format(machine) : "");
        }).on("input", function (event) {
            event.stopPropagation();
        });
        $input.on("input change", show);
        new MutationObserver(mirror).observe(input, {attributes: true, attributeFilter: ["disabled", "readonly", "class", "style"]});
    }

    function scan(root) {
        if (root.matches && root.matches(SELECTOR)) upgrade(root);
        $(root).find(SELECTOR).each(function () { upgrade(this); });
    }

    $(document).on("reset", "form", function () {
        var form = this;
        setTimeout(function () {
            $(form).find(".datesMachine").each(function () { this.value = nativeValue.get.call(this); });
        }, 0);
    });
    // A label still names the hidden input; clicking it goes to the box that is seen
    $(document).on("click", "label", function (event) {
        var input = this.control;
        if (input && input.datesShown) {
            event.preventDefault();
            input.datesShown.focus();
        }
    });

    $(function () {
        scan(document.body);
        new MutationObserver(function (mutations) {
            mutations.forEach(function (mutation) {
                mutation.addedNodes.forEach(function (node) {
                    if (node.nodeType === 1 && node.isConnected) scan(node);
                });
            });
        }).observe(document.body, {childList: true, subtree: true});
    });
})(jQuery);
