/*
 * The scanner page's settings (v2), kept on the device: scannerSettings.get(name) and scannerSettings.open(), the dialog.
 * Asset Dispatch follows the ones about messages. The sounds have their own store (scanFeedback.js), which also reads
 * vibrate from here. Every change applies at once and triggers scannerSettings:changed on document
 */
window.scannerSettings = (function () {
    var KEY = "adamrms.scannerSettings"; // scanFeedback.js reads it too
    var DEFAULTS = {start: "last", size: "normal", camera: true, awake: false, view: "left", tags: true, caseInto: true, sameCode: true, byTag: true, vibrate: true};
    var GROUPS = [
        ["Page", [
            ["start", "Open with", {last: "Last used", lookup: "Look up", checkout: "Check out", checkin: "Check in"}],
            ["size", "Text size", {small: "Small", normal: "Normal", large: "Large"}],
            ["camera", "Camera button"],
            ["awake", "Keep screen on", null, "wakeLock"]
        ]],
        ["Job", [
            ["view", "Show first", {left: "Left", all: "All"}],
            ["tags", "Asset tags on each line"],
            ["caseInto", "Pack into a case after scanning it"]
        ]],
        ["Messages", [
            ["sameCode", "Same code at another business"],
            ["byTag", "Found by its tag"]
        ]]
    ];
    var lock = null;

    function stored() {
        try { return JSON.parse(localStorage.getItem(KEY)) || {}; } catch (e) { return {}; }
    }
    function get(name) {
        var value = stored()[name];
        return typeof value === typeof DEFAULTS[name] ? value : DEFAULTS[name];
    }
    function save(values) {
        try { localStorage.setItem(KEY, JSON.stringify(values)); } catch (e) {}
        $(document).trigger("scannerSettings:changed");
    }
    function set(name, value) {
        var values = stored();
        values[name] = value;
        save(values);
    }

    function applySize() {
        document.documentElement.classList.remove("scan-small", "scan-large");
        if (get("size") !== "normal") document.documentElement.classList.add("scan-" + get("size"));
    }

    /* A page may only ask for it while it is in view, and loses it when it is left */
    function awake() {
        if (!navigator.wakeLock) return;
        if (!get("awake")) {
            if (lock) lock.release();
            lock = null;
        } else if (document.visibilityState === "visible" && (!lock || lock.released)) {
            navigator.wakeLock.request("screen").then(function (granted) { lock = granted; }).catch(function () {});
        }
    }

    function row(setting) {
        var name = setting[0], id = "scannerSetting-" + name;
        if (setting[3] && !(setting[3] in navigator)) return null;
        if (setting[2]) {
            var $select = $("<select class='custom-select custom-select-sm'>").attr("id", id).on("change", function () { set(name, this.value); });
            Object.keys(setting[2]).forEach(function (value) {
                // Only modes the user has
                if (name === "start" && value !== "last" && value !== "lookup" && !$("#barcodeMode [data-mode='" + value + "']").length) return;
                $("<option>").val(value).text(setting[2][value]).appendTo($select);
            });
            $select.val(get(name));
            if ($select.val() === null) $select.val("last");
            return $("<div class='scannerSetting'>").append($("<label class='mb-0 font-weight-normal'>").attr("for", id).text(setting[1]), $select);
        }
        return $("<div class='custom-control custom-switch py-1'>").append(
            $("<input type='checkbox' class='custom-control-input'>").attr("id", id).prop("checked", get(name)).on("change", function () { set(name, this.checked); }),
            $("<label class='custom-control-label font-weight-normal d-block'>").attr("for", id).text(setting[1]));
    }
    function fill($body) {
        $body.empty();
        GROUPS.forEach(function (group) {
            $("<h3>").text(group[0]).appendTo($body);
            group[1].forEach(function (setting) { $body.append(row(setting)); });
        });
        $("<h3>").text("Sounds").appendTo($body);
        window.scanSounds.switches($("<div>").appendTo($body)[0]);
        if (navigator.vibrate) $body.append(row(["vibrate", "Vibration"]));
    }
    function open() {
        var $body = $("<div class='scannerSettings'>");
        fill($body);
        bootbox.dialog({
            title: "Scanner settings", message: $body, onEscape: true, backdrop: true, animate: false, scrollable: true,
            buttons: {
                reset: {label: "Reset", className: "btn-default mr-auto", callback: function () { window.scanSounds.reset(); save({}); fill($body); return false; }},
                ok: {label: "Done", className: "btn-primary"}
            }
        });
    }

    $(document).on("scannerSettings:changed", function () {
        if (!$("[data-scanner-settings]").length) return;
        applySize();
        awake();
    });
    document.addEventListener("visibilitychange", function () { if ($("[data-scanner-settings]").length) awake(); });
    $(function () { $(document).trigger("scannerSettings:changed"); });
    $(document).on("click", "[data-scanner-settings]", open);
    return {get: get, open: open};
})();
