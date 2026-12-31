/*
 * Images in a pdfmake document (fork). pdfmake reads PNG and JPEG only and stops without a document at anything else, so
 * other images (WebP, GIF, also when they are named .png) are drawn as PNG first. One the browser can't read is left out.
 */
window.PdfImages = (function () {
    function readable(source) { return /^data:[^,]*,\s*(iVBORw0KGgo|\/9j\/)/.test(source); }
    function toPng(source) {
        return new Promise(function (resolve) {
            var picture = new Image();
            picture.onload = function () {
                var wide = picture.naturalWidth || 600, tall = picture.naturalHeight || 300, scale = Math.min(1, 1200 / Math.max(wide, tall)), canvas = document.createElement("canvas");
                canvas.width = Math.max(1, Math.round(wide * scale));
                canvas.height = Math.max(1, Math.round(tall * scale));
                canvas.getContext("2d").drawImage(picture, 0, 0, canvas.width, canvas.height);
                resolve(canvas.toDataURL("image/png"));
            };
            picture.onerror = function () { resolve(null); };
            picture.src = source;
        });
    }
    /** → the same definition once every image in it can be read */
    function ready(definition) {
        var found = [];
        (function look(node) {
            if (!node || typeof node !== "object") return;
            if (typeof node.image === "string" && node.image.indexOf("data:") === 0 && !readable(node.image)) found.push(node);
            Object.keys(node).forEach(function (key) { look(node[key]); });
        })([definition.content, definition.background, definition.header, definition.footer]);
        return Promise.all(found.map(function (node) {
            return toPng(node.image).then(function (png) {
                if (png) { node.image = png; return; }
                ["image", "fit", "width", "height"].forEach(function (key) { delete node[key]; });
                node.text = "";
            });
        })).then(function () { return definition; });
    }
    return {ready: ready, toPng: toPng, readable: readable};
})();
