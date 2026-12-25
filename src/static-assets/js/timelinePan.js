/*
 * Sideways panning for the timelines (v2): the dashboard's and the business calendar's (dashboardTimeline.twig) and the
 * job's (project_crewmail.twig). The timeline is an ordinary horizontal scroll area, so swiping, trackpads, shift + wheel
 * and the arrow keys work by themselves; this adds dragging with the mouse and sizes the days.
 */
window.TimelinePan = (function () {
    var PHONE = "(max-width: 575.98px)";

    /**
     * Sizes a timeline's days so that about `visible` of them are in view, never narrower than `minDay` pixels.
     * Returns {day, label} in pixels
     */
    function size(el, days, visible, minDay, labelWidth) {
        var phone = window.matchMedia(PHONE).matches;
        var label = phone ? 112 : (labelWidth || 240);
        var room = (el.clientWidth || 1000) - label;
        var day = Math.max(phone ? Math.min(minDay, 56) : minDay, room / visible); // Phones can't have both
        el.style.setProperty("--tl-label", label + "px");
        el.style.setProperty("--tl-width", Math.floor(label + days * day) + "px");
        return {day: day, label: label};
    }

    /** Drag with the mouse; a drag doesn't open what was under the pointer */
    function attach(el) {
        if (el.tlPan) return;
        el.tlPan = true;
        var startX = 0, startScroll = 0, down = false, moved = false;
        function move(event) {
            if (!down) return;
            var by = event.clientX - startX;
            if (!moved && Math.abs(by) < 5) return;
            moved = true;
            el.classList.add("is-dragging");
            el.scrollLeft = startScroll - by;
            event.preventDefault();
        }
        function up() {
            down = false;
            el.classList.remove("is-dragging");
            document.removeEventListener("pointermove", move);
            document.removeEventListener("pointerup", up);
        }
        el.addEventListener("pointerdown", function (event) {
            moved = false;
            // Touch and pen scroll natively; the scroll bar itself is left alone
            if (event.pointerType !== "mouse" || event.button !== 0 || event.clientY > el.getBoundingClientRect().top + el.clientHeight) return;
            down = true;
            startX = event.clientX;
            startScroll = el.scrollLeft;
            document.addEventListener("pointermove", move);
            document.addEventListener("pointerup", up);
        });
        el.addEventListener("click", function (event) {
            if (!moved) return;
            moved = false;
            event.preventDefault();
            event.stopPropagation();
        }, true);
        el.addEventListener("dragstart", function (event) { event.preventDefault(); }); // Links aren't dragged away
    }

    /** Calls back when the timeline's width changes, also when it is first shown */
    function onResize(el, callback) {
        var width = el.clientWidth;
        new ResizeObserver(function () {
            if (el.clientWidth && el.clientWidth !== width) {
                width = el.clientWidth;
                callback();
            }
        }).observe(el);
    }

    return {size: size, attach: attach, onResize: onResize};
})();
