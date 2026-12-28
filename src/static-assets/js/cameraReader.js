/*
 * Reads codes from the camera (fork), for the barcode scanner widget: ZXing compiled to WebAssembly, which also reads
 * Micro QR. The library (1 MB) is only fetched when a camera is started.
 *
 *   const reader = new CameraReader(root of static-assets);
 *   reader.start(video element, camera's deviceId or null for the rear one, (text, type) => {...}) → promise
 *   reader.stop()
 */
window.CameraReader = (function () {
    /** The names the app has always stored, by the library's */
    const TYPES = {Aztec: "AZTEC", AztecCode: "AZTEC", Codabar: "CODABAR", Code39: "CODE_39", Code39Std: "CODE_39", Code39Ext: "CODE_39", Code93: "CODE_93", Code128: "CODE_128",
        DataMatrix: "DATA_MATRIX", EAN8: "EAN_8", EAN13: "EAN_13", ISBN: "EAN_13", ITF: "ITF", ITF14: "ITF", MaxiCode: "MAXICODE", PDF417: "PDF_417", QRCode: "QR_CODE", QRCodeModel1: "QR_CODE",
        QRCodeModel2: "QR_CODE", MicroQRCode: "MICRO_QR_CODE", UPCA: "UPC_A", UPCE: "UPC_E"};
    const READ = ["Aztec", "Codabar", "Code39", "Code93", "Code128", "DataMatrix", "EAN8", "EAN13", "ITF", "PDF417", "QRCode", "MicroQRCode", "UPCA", "UPCE"];
    const PAUSE = 60; // ms between two looks
    let library = null;

    function load(root) {
        if (!library) library = new Promise(function (resolve, reject) {
            const script = document.createElement("script");
            script.src = root + "/libs/zxing-wasm/reader.v3.1.9.js";
            script.onload = resolve;
            script.onerror = () => reject(new Error("The code reader could not be loaded"));
            document.head.appendChild(script);
        }).then(() => window.ZXingWASM.prepareZXingModule({
            overrides: {locateFile: file => file.endsWith(".wasm") ? root + "/libs/zxing-wasm/zxing_reader.v3.1.9.wasm" : file}, fireImmediately: true
        })).then(() => window.ZXingWASM);
        library.catch(() => { library = null; }); // Tried again with the next start
        return library;
    }

    /** UPC codes come in their long EAN form; the app stores what is printed under the bars */
    function normalise(result) {
        const type = TYPES[result.format];
        let text = result.text;
        if (type === "EAN_13" && /^0\d{12}$/.test(text)) return {text: text.slice(1), type: "UPC_A"};
        if (type === "UPC_E") {
            const m = /^0?0?([01])(\d{5})(\d{5})(\d)$/.exec(text.padStart(13, "0"));
            if (m) {
                const [maker, item] = [m[2], m[3]];
                let six = null;
                if (/^\d\d[012]00$/.test(maker) && /^00/.test(item)) six = maker.slice(0, 2) + item.slice(2) + maker[2];
                else if (/00$/.test(maker) && /^000/.test(item)) six = maker.slice(0, 3) + item.slice(3) + "3";
                else if (/0$/.test(maker) && /^0000/.test(item)) six = maker.slice(0, 4) + item.slice(4) + "4";
                else if (/^0000[5-9]$/.test(item)) six = maker + item[4];
                if (six) text = m[1] + six + m[4];
            }
        }
        return {text: text, type: type};
    }

    function Reader(root) {
        let stream = null, video = null, run = 0;
        const canvas = document.createElement("canvas"), context = canvas.getContext("2d", {willReadFrequently: true});

        /** One look at the picture: by turns all of it, and its middle at full resolution for tiny codes */
        async function look(zxing, close) {
            const [width, height] = [video.videoWidth, video.videoHeight];
            if (!width || video.readyState < 2) return null;
            const side = Math.round(Math.min(width, height) * .6);
            const area = close ? [(width - side) / 2, (height - side) / 2, side, side] : [0, 0, width, height];
            const scale = close ? Math.min(2, 1000 / side) : Math.min(1, 1280 / Math.max(width, height));
            canvas.width = Math.round(area[2] * scale);
            canvas.height = Math.round(area[3] * scale);
            context.drawImage(video, ...area, 0, 0, canvas.width, canvas.height);
            const found = await zxing.readBarcodes(context.getImageData(0, 0, canvas.width, canvas.height), {formats: READ, tryHarder: true, maxNumberOfSymbols: 1});
            return found.length && found[0].isValid && found[0].text !== "" ? normalise(found[0]) : null;
        }

        this.start = async function (element, deviceId, found) {
            this.stop();
            const mine = ++run;
            video = element;
            const wanted = {width: {ideal: 1920}, height: {ideal: 1080}, advanced: [{focusMode: "continuous"}]};
            if (deviceId) wanted.deviceId = {exact: deviceId}; else wanted.facingMode = {ideal: "environment"};
            const opened = await navigator.mediaDevices.getUserMedia({video: wanted, audio: false});
            if (mine !== run) return void opened.getTracks().forEach(track => track.stop()); // Stopped meanwhile
            stream = opened;
            video.srcObject = stream;
            await video.play().catch(() => {});
            const zxing = await load(root);
            let close = false;
            (async function next() {
                while (mine === run) {
                    try {
                        const code = await look(zxing, close = !close);
                        if (code && mine === run) found(code.text, code.type || "UNKNOWN");
                    } catch (error) { console.error(error); }
                    await new Promise(resolve => setTimeout(resolve, PAUSE));
                }
            })();
        };
        this.stop = function () {
            run++;
            if (stream) stream.getTracks().forEach(track => track.stop());
            stream = null;
            if (video) video.srcObject = null;
        };
    }
    Reader.normalise = normalise;
    return Reader;
})();
