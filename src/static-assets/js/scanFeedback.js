/*
 * Sounds and vibration for barcode scans, so a scan can be judged without looking at the screen.
 * scanFeedback(kind): done (it worked), already (nothing changed), problem (look at the screen), unknown (code not known),
 * undo, finish (nothing left to do), lost (no connection). A new sound cuts off the one before.
 * Each sound can be switched off on the device: a button with data-scan-sound-toggle opens the switches,
 * and scanSounds.switches(element) puts them elsewhere (scannerSettings.js).
 */
(function () {
    var KEY = "adamrms.scanSounds";
    var SOUNDS = {
        success: {name: "Success", file: "success"},
        alert: {name: "Alert", file: "alert"},
        error: {name: "Error and undo", file: "error"},
        finish: {name: "Fully packed", file: "done"},
        lost: {name: "Connection lost", file: "connection-lost"}
    };
    var KINDS = {done: "success", already: "success", problem: "alert", unknown: "error", undo: "error", finish: "finish", lost: "lost"};
    var VIBRATE = {done: 40, already: [30, 50, 30], unknown: [120], problem: [80, 60, 80, 60, 80], undo: 40, finish: [60, 60, 200], lost: [300]};
    var folder = (document.currentScript ? document.currentScript.src : "").replace(/js\/scanFeedback\.js.*$/, "sounds/");
    var audio = null, playing = null, files = {}, buffers = {};

    /* The switched-off sounds. "off" is from when there was one switch for all */
    function off() {
        try {
            var stored = window.localStorage.getItem(KEY);
            if (stored === "off") return Object.keys(SOUNDS);
            return stored && stored !== "on" ? stored.split(",") : [];
        } catch (e) {
            return [];
        }
    }
    function setOff(sounds) {
        try {
            window.localStorage.setItem(KEY, sounds.length ? sounds.join(",") : "on");
        } catch (e) {}
    }

    /* A scanner setting (scannerSettings.js), which not every page with sounds loads */
    function vibrates() {
        try { return (JSON.parse(window.localStorage.getItem("adamrms.scannerSettings")) || {}).vibrate !== false; } catch (e) { return true; }
    }

    /* Fetched with the page, so the connection-lost sound is there when the connection isn't */
    Object.keys(SOUNDS).forEach(function (sound) {
        if (window.fetch) files[sound] = fetch(folder + SOUNDS[sound].file + ".mp3").then(function (answer) { return answer.ok ? answer.arrayBuffer() : null; }).catch(function () { return null; });
    });
    function context() {
        var Context = window.AudioContext || window.webkitAudioContext;
        if (!audio && Context) audio = new Context();
        if (audio && audio.state === "suspended") audio.resume();
        return audio;
    }
    function stop() {
        if (playing) try { playing.stop(); } catch (e) {}
        playing = null;
    }
    function play(sound) {
        if (!context() || !files[sound]) return;
        var turn = play.turn = (play.turn || 0) + 1;
        buffers[sound] = buffers[sound] || files[sound].then(function (data) {
            return data && new Promise(function (resolve) { audio.decodeAudioData(data, resolve, function () { resolve(null); }); });
        });
        buffers[sound].then(function (buffer) {
            if (!buffer || turn !== play.turn) return;
            stop();
            playing = audio.createBufferSource();
            playing.buffer = buffer;
            playing.connect(audio.destination);
            playing.start();
        });
    }
    /* Already scanned: two short beeps, so it doesn't sound as if something changed */
    function beepTwice() {
        if (!context()) return;
        play.turn = (play.turn || 0) + 1;
        stop();
        [0, 0.12].forEach(function (delay) {
            var start = audio.currentTime + 0.01 + delay, oscillator = audio.createOscillator(), gain = audio.createGain();
            oscillator.frequency.value = 660;
            gain.gain.setValueAtTime(0.0001, start);
            gain.gain.exponentialRampToValueAtTime(0.25, start + 0.01);
            gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.07);
            oscillator.connect(gain).connect(audio.destination);
            oscillator.start(start);
            oscillator.stop(start + 0.09);
        });
    }

    window.scanFeedback = function (kind) {
        if (!KINDS[kind]) kind = "problem";
        if (off().indexOf(KINDS[kind]) < 0) {
            try {
                if (kind === "already") beepTwice();
                else play(KINDS[kind]);
            } catch (e) {}
        }
        if (navigator.vibrate && vibrates()) {
            try {
                navigator.vibrate(VIBRATE[kind]);
            } catch (e) {}
        }
    };

    /* ---- The switches ---- */

    function draw(container) {
        var silent = off(), all = silent.length >= Object.keys(SOUNDS).length;
        document.querySelectorAll("[data-scan-sound-toggle]").forEach(function (button) {
            button.title = "Sounds";
            button.setAttribute("aria-label", all ? "Sounds: off" : "Sounds");
            var icon = button.querySelector("i") || button.appendChild(document.createElement("i"));
            icon.className = "fas fa-fw " + (all ? "fa-volume-mute" : "fa-volume-up");
        });
        (container || document).querySelectorAll(".scanSoundSwitch").forEach(function (box) {
            box.checked = box.value === "all" ? !silent.length : silent.indexOf(box.value) < 0;
            box.indeterminate = box.value === "all" && !all && silent.length > 0;
        });
    }
    /* The switches into a dropdown's menu or a dialog */
    function switches(container) {
        var id = ++switches.count;
        [["all", "All sounds"]].concat(Object.keys(SOUNDS).map(function (sound) { return [sound, SOUNDS[sound].name]; })).forEach(function (entry) {
            var row = document.createElement("div"), box = document.createElement("input"), label = document.createElement("label");
            row.className = "custom-control custom-switch py-1" + (entry[0] === "all" ? " border-bottom mb-1 pb-2" : "");
            box.type = "checkbox";
            box.className = "custom-control-input scanSoundSwitch";
            box.id = "scanSound" + id + entry[0];
            box.value = entry[0];
            label.className = "custom-control-label font-weight-normal d-block";
            label.htmlFor = box.id;
            label.textContent = entry[1];
            row.appendChild(box);
            row.appendChild(label);
            container.appendChild(row);
        });
        // Stays open for the next switch
        container.addEventListener("click", function (event) { event.stopPropagation(); });
        container.addEventListener("change", function (event) {
            var box = event.target;
            if (box.value === "all") setOff(box.checked ? [] : Object.keys(SOUNDS));
            else setOff(off().filter(function (sound) { return sound !== box.value; }).concat(box.checked ? [] : [box.value]));
            draw();
            if (box.checked) play(box.value === "all" ? "success" : box.value);
        });
        draw(container);
    }
    switches.count = 0;
    function build(button) {
        var holder = document.createElement("div");
        holder.className = "dropdown scanSounds";
        button.parentNode.insertBefore(holder, button);
        holder.appendChild(button);
        button.setAttribute("data-toggle", "dropdown");
        button.setAttribute("aria-haspopup", "true");
        button.setAttribute("aria-expanded", "false");
        var menu = document.createElement("div");
        menu.className = "dropdown-menu dropdown-menu-right px-3 py-2";
        menu.style.minWidth = "13rem";
        switches(menu);
        holder.appendChild(menu);
    }
    window.scanSounds = {switches: switches, reset: function () { setOff([]); draw(); }};
    document.addEventListener("DOMContentLoaded", function () {
        document.querySelectorAll("[data-scan-sound-toggle]").forEach(function (button) { build(button); });
        draw();
    });
})();
