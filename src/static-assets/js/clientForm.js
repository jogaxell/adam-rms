/*
 * The client form (fork), see common/macros/clientForm.twig.
 * ClientForm.open({client, name, done(id, name), cancel()}): with a client it is edited, without one a new client
 * is made, its name filled in from `name`. done is called once saved, cancel when closed without saving.
 */
window.ClientForm = (function ($) {
    "use strict";
    var options = {}, saved = null;

    function modal() { return $("#clientModal"); }

    function open(o) {
        options = o || {};
        saved = null;
        var client = options.client || {}, $form = $("#clientForm");
        $form[0].reset();
        $form.find(".is-invalid").removeClass("is-invalid");
        $form.find("[name]").not("[type='checkbox'], [name='clients_supplier']").each(function () {
            var value = client[this.name];
            $(this).val(value === null || value === undefined ? "" : value);
        });
        if (!options.client) $("#clientName").val(options.name || "");
        $("#clientSupplier").prop("checked", Number(client.clients_supplier) === 1);
        $("#clientModalTitle").text(options.client ? "Edit " + client.clients_name : "New client");
        $("#clientSave").prop("disabled", false).text(options.client ? "Save changes" : "Create client");
        modal().modal("show");
    }

    function failed(message) {
        $("#clientSave").prop("disabled", false);
        bootbox.alert(message);
    }

    $(function () {
        modal().appendTo("body")
            .on("shown.bs.modal", function () { $("#clientName").trigger("focus"); })
            .on("hidden.bs.modal", function () {
                var o = options;
                options = {};
                if (saved) { if (o.done) o.done(saved.id, saved.name); }
                else if (o.cancel) o.cancel();
            });
        $("#clientForm").on("submit", function (event) {
            event.preventDefault();
            var $name = $("#clientName"), name = $.trim($name.val());
            $name.toggleClass("is-invalid", !name);
            if (!name) return $name.trigger("focus");
            var editing = !!options.client, id = editing ? options.client.clients_id : null;
            var data = $(this).serializeArray().filter(function (field) { return editing || field.name !== "clients_id"; });
            $("#clientSave").prop("disabled", true);
            $.post((window.PICKERS_ROOT || "") + "/api/clients/" + (editing ? "edit" : "new") + ".php", {formData: data}, null, "json")
                .done(function (result) {
                    if (!result.result) return failed(result.error && result.error.message ? result.error.message : "Could not save the client");
                    saved = {id: editing ? id : result.response.clients_id, name: name};
                    modal().modal("hide");
                })
                .fail(function () { failed("Could not save the client - please check your connection"); });
        });
    });

    return {open: open};
})(jQuery);
