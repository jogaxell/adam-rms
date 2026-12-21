/*
 * Sounds and vibration for barcode scans, so a scan can be judged without looking at the screen.
 * scanFeedback(kind) with kind done, already, unknown or problem. Sounds can be switched off per device:
 * any element with data-scan-sound-toggle becomes a switch for it.
 */
(function () {
    var KEY = "adamrms.scanSounds";
    var TONES = {
        done: [[880, 0.09]],
        already: [[660, 0.07], [660, 0.07]],
        unknown: [[330, 0.25]],
        problem: [[520, 0.12], [390, 0.12], [260, 0.22]]
    };
    var VIBRATE = {done: 40, already: [30, 50, 30], unknown: [120], problem: [80, 60, 80, 60, 80]};
    var audio = null;

    function soundsOn() {
        try {
            return window.localStorage.getItem(KEY) !== "off";
        } catch (e) {
            return true;
        }
    }
    function setSounds(on) {
        try {
            window.localStorage.setItem(KEY, on ? "on" : "off");
        } catch (e) {}
    }

    function play(kind) {
        var Context = window.AudioContext || window.webkitAudioContext;
        if (!Context) return;
        if (!audio) audio = new Context();
        if (audio.state === "suspended") audio.resume();
        var start = audio.currentTime + 0.01;
        TONES[kind].forEach(function (tone) {
            var oscillator = audio.createOscillator();
            var gain = audio.createGain();
            oscillator.type = kind === "problem" || kind === "unknown" ? "square" : "sine";
            oscillator.frequency.value = tone[0];
            gain.gain.setValueAtTime(0.0001, start);
            gain.gain.exponentialRampToValueAtTime(0.25, start + 0.01);
            gain.gain.exponentialRampToValueAtTime(0.0001, start + tone[1]);
            oscillator.connect(gain).connect(audio.destination);
            oscillator.start(start);
            oscillator.stop(start + tone[1] + 0.02);
            start += tone[1] + 0.05;
        });
    }

    window.scanFeedback = function (kind) {
        if (!TONES[kind]) kind = "problem";
        if (soundsOn()) {
            try {
                play(kind);
            } catch (e) {}
        }
        if (navigator.vibrate) {
            try {
                navigator.vibrate(VIBRATE[kind]);
            } catch (e) {}
        }
    };

    function drawToggle(button) {
        var on = soundsOn();
        button.setAttribute("aria-pressed", on ? "true" : "false");
        button.title = on ? "Scan sounds are on for this device" : "Scan sounds are off for this device";
        var icon = button.querySelector("i") || button.appendChild(document.createElement("i"));
        icon.className = "fas fa-fw " + (on ? "fa-volume-up" : "fa-volume-mute");
    }
    document.addEventListener("click", function (event) {
        var button = event.target.closest("[data-scan-sound-toggle]");
        if (!button) return;
        event.preventDefault();
        setSounds(!soundsOn());
        document.querySelectorAll("[data-scan-sound-toggle]").forEach(drawToggle);
        if (soundsOn()) scanFeedback("done");
    });
    document.addEventListener("DOMContentLoaded", function () {
        document.querySelectorAll("[data-scan-sound-toggle]").forEach(drawToggle);
    });
})();
