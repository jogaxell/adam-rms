/*
 * Sideways panning for the timelines (v2): the dashboard's and the business calendar's (dashboardTimeline.twig) and the
 * job's (project_crewmail.twig). The timeline is an ordinary horizontal scroll area, so swiping, trackpads, shift + wheel
 * and the arrow keys work by themselves; this adds dragging with the mouse, zooming with buttons or two fingers, and sizes
 * the days. The wheel alone scrolls the page, as everywhere.
 */
window.TimelinePan = (function () {
    var PHONE = "(max-width: 575.98px)";

    /**
     * Sizes a timeline's days so that about `visible` of them are in view, never narrower than `minDay` pixels.
     * Zooming (attach) changes that, from all days in view to one. Returns {day, label} in pixels
     */
    function size(el, days, visible, minDay, labelWidth) {
        var phone = window.matchMedia(PHONE).matches;
        var label = phone ? 112 : (labelWidth || 240);
        var room = (el.clientWidth || 1000) - label;
        var day = Math.max(phone ? Math.min(minDay, 56) : minDay, room / visible); // Phones can't have both
        var least = Math.min(day, Math.max(room / days, 12)), most = Math.max(day, room);
        el.tlZoom = Math.min(most / day, Math.max(least / day, el.tlZoom || 1));
        el.tlLimits = {least: least / day, most: most / day};
        (el.tlButtons || []).forEach(function (button) {
            button.disabled = button.dataset.zoom === "in" ? el.tlZoom >= el.tlLimits.most * .999 : el.tlZoom <= el.tlLimits.least * 1.001;
        });
        day *= el.tlZoom;
        el.classList.toggle("is-narrow", day < 48);
        el.style.setProperty("--tl-label", label + "px");
        el.style.setProperty("--tl-width", Math.floor(label + days * day) + "px");
        return {day: day, label: label};
    }

    /**
     * Zooms by a factor, keeping the time at clientX where it is. False at the limit. redraw draws the timeline again; it is
     * told how far along the days (0 to 1) that time is, and how many pixels into the view it stays
     */
    function zoom(el, factor, clientX, redraw) {
        var limits = el.tlLimits, before = el.tlZoom || 1;
        if (!limits) return false;
        var after = Math.min(limits.most, Math.max(limits.least, before * factor));
        if (Math.abs(after / before - 1) < .001) return false;
        var track = el.querySelector(".tl-track"), label = track ? track.offsetLeft : 0;
        var x = Math.max(0, clientX - el.getBoundingClientRect().left - label);
        var at = (el.scrollLeft + x) / (el.scrollWidth - label);
        el.tlZoom = after;
        redraw(at, x);
        el.scrollLeft = at * (el.scrollWidth - label) - x;
        return true;
    }

    function attachZoom(el, redraw, buttons) {
        var pending = 1, x = 0, frame = null;
        function soon(factor, clientX) {
            pending *= factor;
            x = clientX;
            if (frame) return;
            frame = requestAnimationFrame(function () {
                var by = pending;
                frame = null;
                pending = 1;
                zoom(el, by, x, redraw);
            });
        }
        // The buttons (data-zoom "in" or "out") zoom around the middle of what is in view
        el.tlButtons = Array.prototype.slice.call(buttons || []);
        el.tlButtons.forEach(function (button) {
            button.addEventListener("click", function () {
                var track = el.querySelector(".tl-track"), box = el.getBoundingClientRect(), label = track ? track.offsetLeft : 0;
                zoom(el, button.dataset.zoom === "in" ? 1.5 : 1 / 1.5, box.left + label + (el.clientWidth - label) / 2, redraw);
            });
        });
        el.addEventListener("wheel", function (event) {
            if (!event.ctrlKey || !el.tlLimits) return;
            event.preventDefault();
            var pixels = event.deltaY * (event.deltaMode === 1 ? 33 : event.deltaMode === 2 ? 400 : 1);
            // A trackpad's pinch comes as ctrl + wheel in small steps
            soon(Math.exp(-Math.max(-150, Math.min(150, pixels)) * (Math.abs(pixels) < 50 ? .01 : .002)), event.clientX);
        }, {passive: false});
        // Two fingers
        var apart = 0;
        function fingers(event) {
            var a = event.touches[0], b = event.touches[1];
            return {apart: Math.max(20, Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY)), x: (a.clientX + b.clientX) / 2};
        }
        // Bound to what is touched first, as redrawing takes the element under the finger away and its events with it
        function pinch(event) {
            if (event.touches.length !== 2) return;
            event.preventDefault();
            var now = fingers(event);
            soon(now.apart / apart, now.x);
            apart = now.apart;
        }
        el.addEventListener("touchstart", function (event) {
            if (event.touches.length !== 2) return;
            event.preventDefault();
            apart = fingers(event).apart;
            Array.prototype.forEach.call(event.touches, function (touch) {
                if (touch.target.tlPinch) return;
                touch.target.tlPinch = true;
                touch.target.addEventListener("touchmove", pinch, {passive: false});
            });
        }, {passive: false});
    }

    /** Drag with the mouse; a drag doesn't open what was under the pointer. With redraw, the timeline can be zoomed too, also with these buttons */
    function attach(el, redraw, buttons) {
        if (el.tlPan) return;
        el.tlPan = true;
        if (redraw) attachZoom(el, redraw, buttons);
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
            if (el.clientWidth === width) return;
            width = el.clientWidth;
            if (width) callback();
        }).observe(el);
    }

    return {size: size, attach: attach, onResize: onResize};
})();
