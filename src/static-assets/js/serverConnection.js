/*
 * "Can't connect to server" over a scanner page (v2). Shown when a request gets no answer or the network goes, and taken
 * away as soon as the server answers again. Nothing can be scanned meanwhile, so nobody believes a scan was saved.
 * window.serverConnection.lost says whether it is shown; needs scanFeedback.js for the sound
 */
(function () {
    var ping = (document.currentScript ? document.currentScript.src : "").replace(/static-assets\/js\/serverConnection\.js.*$/, "api/warehouse/ping.php");
    var $screen = null, timer = null, checking = false, leaving = false;
    window.serverConnection = {lost: false};

    function check(always) {
        if (checking) return;
        checking = true;
        clearTimeout(timer);
        $.ajax({url: ping, cache: false, timeout: 5000, dataType: "json", global: false}).done(function (answer) {
            if (answer && answer.result) back();
            else lose();
        }).fail(lose).always(function () {
            checking = false;
            if (window.serverConnection.lost) timer = setTimeout(check, 3000);
            if ($screen) $screen.find("button").prop("disabled", false);
        });
    }
    function lose() {
        if (window.serverConnection.lost || leaving) return;
        window.serverConnection.lost = true;
        $screen = $("<div role='alert' tabindex='-1'>").addClass("connectionLost").append($("<i class='fas fa-wifi' aria-hidden='true'>"), $("<strong>").text("Can't connect to server"),
            $("<button type='button' class='btn btn-primary btn-lg'>").text("Try again").on("click", function () { $(this).prop("disabled", true); check(); })).appendTo(document.body);
        $screen.trigger("focus");
        if (window.scanFeedback) scanFeedback("lost");
    }
    function back() {
        if (!window.serverConnection.lost) return;
        window.serverConnection.lost = false;
        clearTimeout(timer);
        $screen.remove();
        $screen = null;
        $(document).trigger("serverConnection:back");
    }
    window.addEventListener("beforeunload", function () {
        leaving = true;
        setTimeout(function () { leaving = false; }, 3000); // The page may stay, as after a download
    });
    window.addEventListener("offline", lose);
    window.addEventListener("online", function () { if (window.serverConnection.lost) check(); });
    // No answer at all, or a proxy saying that the server is away. One failed request can have another reason, so it is asked
    $(document).ajaxError(function (event, xhr, settings, error) {
        if (error === "abort" || leaving) return;
        if (xhr.status === 0 || (xhr.status >= 502 && xhr.status <= 504) || (xhr.status >= 520 && xhr.status <= 530)) check();
    });
})();
