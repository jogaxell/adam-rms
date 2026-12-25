/*
 * A session that has ended (fork): any API call answering with the error code AUTH shows one dialog that says so and
 * leads to the sign-in page and back here, instead of an "AUTH FAIL" message. Covers jQuery and fetch calls.
 */
(function () {
    var shown = false;

    function loginUrl() {
        return (window.PICKERS_ROOT || "") + "/login/?return=" + encodeURIComponent(window.location.href);
    }

    function isAuthError(body) {
        return !!(body && body.error && body.error.code === "AUTH");
    }

    function sessionEnded() {
        if (shown) return;
        shown = true;
        var dark = document.body.classList.contains("dark-mode");
        var overlay = document.createElement("div");
        overlay.id = "sessionEnded";
        overlay.setAttribute("role", "alertdialog");
        overlay.setAttribute("aria-modal", "true");
        overlay.setAttribute("aria-labelledby", "sessionEndedText");
        overlay.style.cssText = "position:fixed;top:0;right:0;bottom:0;left:0;z-index:30000;display:flex;align-items:center;justify-content:center;padding:1rem;background:rgba(0,0,0,.6)";
        overlay.innerHTML = '<div class="card mb-0" style="max-width:24rem;width:100%;background:' + (dark ? "#343a40" : "#fff") + ";color:" + (dark ? "#fff" : "#212529") + '">' +
            '<div class="card-body text-center">' +
            '<p class="h5 mb-3" id="sessionEndedText">Your session has ended &mdash; please sign in again</p>' +
            '<p class="small mb-3">Anything you hadn\'t saved on this page may need to be entered again.</p>' +
            '<a class="btn btn-primary btn-block" id="sessionEndedSignIn">Sign in again</a>' +
            "</div></div>";
        document.body.appendChild(overlay);
        var button = overlay.querySelector("#sessionEndedSignIn");
        button.href = loginUrl();
        button.addEventListener("click", function () { button.href = loginUrl(); }); // The page's address (e.g. its tab) may have changed
        button.focus();
        // Nothing behind it can be used any more, so the keyboard stays on the button
        document.addEventListener("focusin", function (event) {
            event.stopImmediatePropagation(); // Open Bootstrap dialogs would otherwise take the focus back
            if (!overlay.contains(event.target)) button.focus();
        }, true);
    }

    window.sessionEnded = sessionEnded;
    window.isAuthError = isAuthError;

    if (window.jQuery) {
        jQuery(document).ajaxComplete(function (event, xhr) {
            var body = xhr.responseJSON;
            if (!body && typeof xhr.responseText === "string" && xhr.responseText.indexOf('"AUTH"') !== -1) {
                try { body = JSON.parse(xhr.responseText); } catch (e) {}
            }
            if (isAuthError(body)) sessionEnded();
        });
    }

    if (window.fetch) {
        var originalFetch = window.fetch;
        window.fetch = function (input, init) {
            return originalFetch.call(this, input, init).then(function (response) {
                var url = response.url || "";
                if (url.indexOf("/api/") !== -1 && (response.headers.get("Content-Type") || "").indexOf("json") !== -1) {
                    response.clone().json().then(function (body) {
                        if (isAuthError(body)) sessionEnded();
                    }).catch(function () {});
                }
                return response;
            });
        };
    }
})();
