/*
 * The contents of a case that isn't fixed, asked for once the case is picked or checked out: Asset Dispatch and the scanner
 * page. Units are scanned or ticked, never chosen by the app; Skip leaves them open on the list. One case after the other.
 * caseContents.ask({send(endpoint, data), done(response), failed(message)}, [assets_id of the cases])
 */
window.caseContents = (function () {
    const waiting = [];
    let open = false;
    const usable = (unit, line) => !unit.reason && (unit.chosen || line.open > 0);

    function next() {
        if (open || !waiting.length) return;
        const {page, id} = waiting.shift();
        open = true;
        const finished = () => { open = false; next(); };
        page.send("caseUnits.php", {"case": id}).done(function (answer) {
            const lines = answer && answer.result ? answer.response.lines.filter(line => line.units.some(unit => usable(unit, line))) : [];
            if (!lines.length) return finished();
            const contents = answer.response["case"];
            window.unitDialog({
                title: "Contents of " + aTag(contents.tag), verb: contents.step === "out" ? "Check out" : "Pick", cancel: "Skip", empty: "",
                groups: lines.map(line => ({key: line.id, name: line.name, limit: line.limit, open: line.open})),
                rows: [].concat(...lines.map(line => line.units.map(unit => ({
                    value: unit.assets_id, tag: aTag(unit.tag), codes: unit.codes, isNew: !unit.chosen, group: line.id, usable: usable(unit, line), hidden: !usable(unit, line),
                    fill: function ($text) {
                        $("<b>").text(aTag(unit.tag)).appendTo($text);
                        if (unit.chosen) $("<span class='badge badge-info ml-2'>").text("chosen for this line").appendTo($text);
                        if (unit.location) $("<small>").text(unit.location).appendTo($text);
                        if (unit.reason) $("<small class='text-danger'>").text(unit.reason).appendTo($text);
                        if (unit.warning) $("<small class='text-warning'>").text(unit.warning).appendTo($text);
                    },
                })))),
                done: function (ids) {
                    window.caseChoice.post(data => page.send("casePack.php", data), {"case": id, "assets_id": ids}).done(function (packed) {
                        if (packed && packed.result) {
                            page.done(packed.response);
                            packed.response.caseContents.forEach(inner => waiting.push({page: page, id: inner}));
                            next();
                        } else if (!packed || !packed.error || packed.error.code !== "INCASE") page.failed(packed && packed.error && packed.error.message);
                    }).fail(() => page.failed());
                },
                closed: finished,
            });
        }).fail(finished);
    }

    return {
        ask: function (page, ids) {
            ids.forEach(id => { if (!waiting.some(item => item.id === id)) waiting.push({page: page, id: id}); });
            next();
        },
    };
})();
