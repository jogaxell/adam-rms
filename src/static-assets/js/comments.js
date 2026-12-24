/*
 * Editing and deleting comments in place (fork), see common/macros/comments.twig. One comment can be on the page
 * twice (the project's overview and its history): both are changed.
 */
$(function () {
    var kinds = {
        project: {edit: "projects/editComment.php", remove: "projects/deleteComment.php", id: "comment_id", noun: "comment"},
        message: {edit: "maintenance/job/editMessage.php", remove: "maintenance/job/deleteMessage.php", id: "message_id", noun: "message"}
    };
    function copies($comment) {
        return $('[data-comment-kind="' + $comment.data("comment-kind") + '"][data-comment-id="' + $comment.data("comment-id") + '"]');
    }
    function asHtml(text) {
        return $("<div>").text(text).html().replace(/\n/g, "<br>");
    }

    $(document).on("click", ".commentEdit", function () {
        var $button = $(this), $comment = $button.closest("[data-comment-id]"), kind = kinds[$comment.data("comment-kind")];
        if ($comment.find(".commentEditor").length) return;
        var rich = $comment.is("[data-comment-rich]"), $body = $comment.find(".commentBody");
        var $editor = $('<form class="commentEditor my-1"><div class="mb-1"></div>' +
            '<button type="submit" class="btn btn-sm btn-primary mr-1">Save</button><button type="button" class="btn btn-sm btn-default commentCancel">Cancel</button></form>');
        var $input = rich ? $("<div>") : $('<textarea class="form-control" rows="3">').val($comment.attr("data-text"));
        $input.attr("aria-label", "Edit " + kind.noun).appendTo($editor.children("div"));
        $body.prop("hidden", true).after($editor);

        function close() {
            if (rich) $input.summernote("destroy");
            $editor.remove();
            $body.prop("hidden", false);
            $button.trigger("focus");
        }
        function keys(event) {
            if (event.key === "Escape") {
                event.preventDefault();
                close();
            } else if (event.key === "Enter" && (event.ctrlKey || event.metaKey)) {
                event.preventDefault();
                $editor.trigger("submit");
            }
        }
        if (rich) {
            $input.html($body.html()).summernote({
                focus: true, disableDragAndDrop: true,
                toolbar: [["font", ["style", "bold", "italic", "underline", "strikethrough", "clear"]], ["para", ["ul", "ol", "paragraph"]], ["insert", ["link", "hr"]]],
                callbacks: {onKeydown: keys}
            });
        } else {
            $input.on("keydown", keys).trigger("focus");
        }
        $editor.on("click", ".commentCancel", close);
        $editor.on("submit", function (event) {
            event.preventDefault();
            var data = {text: rich ? $input.summernote("code") : $input.val()};
            data[kind.id] = $comment.data("comment-id");
            ajaxcall(kind.edit, data, function (result) {
                close();
                var saved = result.response, $all = copies($comment);
                if (!rich) $all.attr("data-text", saved.text);
                $all.find(".commentBody").html(rich ? saved.text : asHtml(saved.text));
                if (saved.edited) $all.find(".commentEdited").prop("hidden", false).attr("title", "Edited " + moment(saved.edited.at, "YYYY-MM-DD HH:mm:ss").format("ddd D MMM YYYY, HH:mm") + " by " + saved.edited.by);
            }, false);
        });
    });

    $(document).on("click", ".commentDelete", function () {
        var $comment = $(this).closest("[data-comment-id]"), kind = kinds[$comment.data("comment-kind")];
        bootbox.confirm({
            message: "Delete this " + kind.noun + "?",
            buttons: {confirm: {label: "Delete", className: "btn-danger"}, cancel: {label: "Cancel", className: "btn-default"}},
            callback: function (confirmed) {
                if (!confirmed) return;
                var data = {};
                data[kind.id] = $comment.data("comment-id");
                ajaxcall(kind.remove, data, function () {
                    copies($comment).remove();
                    $(document).trigger("comment:deleted", [$comment.data("comment-kind")]);
                }, false);
            }
        });
    });
});
