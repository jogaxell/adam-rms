/* A unit inside a case: the server answers INCASE, and the request is sent again with inCase = book | takeout */
window.caseChoice = {
    /* then(choice), with null when the question is closed unanswered. message is escaped by the server */
    ask: function (message, then) {
        let choice = null;
        const dialog = bootbox.dialog({
            title: message, message: "<span></span>", className: "caseQuestion", onEscape: true, animate: false, // A click while fading in would not close it
            buttons: {
                takeout: {label: "Take out for this job", className: "btn-default", callback: () => { choice = "takeout"; }},
                book: {label: "Book case", className: "btn-primary", callback: () => { choice = "book"; }}
            }
        });
        dialog.find(".modal-body").remove();
        dialog.on("hidden.bs.modal", () => then(choice));
    },
    /* For requests made with $.ajax: resolves with the answer to the request with the choice in it */
    post: function (send, data) {
        return send(data).then(function (answer) {
            if (!answer || answer.result || !answer.error || answer.error.code !== "INCASE") return answer;
            const done = $.Deferred();
            window.caseChoice.ask(answer.error.message, function (choice) {
                if (!choice) return done.resolve(answer);
                send(Object.assign({}, data, {inCase: choice})).then(function (again) {
                    if (again && again.response && typeof again.response === "object") again.response.inCase = choice; // So a preview isn't asked twice
                    done.resolve(again);
                }, done.reject);
            });
            return done.promise();
        });
    }
};
