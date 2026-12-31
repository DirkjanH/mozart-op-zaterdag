(async function () {
    const status = document.getElementById('flyer-status');
    const knop = document.getElementById('genereer-knop');
    if (!status || !knop || !status.dataset.pdfUrl) {
        return;
    }

    try {
        const pdfjs = await import('../vendor/pdfjs/pdf.min.js');
        const pdfjsMap = new URL('../vendor/pdfjs/', document.baseURI);
        pdfjs.GlobalWorkerOptions.workerSrc = new URL('pdf.worker.min.js', pdfjsMap).href;
        const taak = pdfjs.getDocument({
            url: status.dataset.pdfUrl,
            cMapUrl: new URL('cmaps/', pdfjsMap).href,
            cMapPacked: true,
            standardFontDataUrl: new URL('standard_fonts/', pdfjsMap).href,
            iccUrl: new URL('iccs/', pdfjsMap).href,
            wasmUrl: new URL('wasm/', pdfjsMap).href,
            isEvalSupported: false,
            enableXfa: false,
        });
        let jpg;
        try {
            const pdf = await taak.promise;
            const pagina = await pdf.getPage(1);
            const basis = pagina.getViewport({ scale: 1 });
            const schaal = Math.min(2, 4096 / Math.max(basis.width, basis.height));
            const formaat = pagina.getViewport({ scale: schaal });
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.floor(formaat.width));
            canvas.height = Math.max(1, Math.floor(formaat.height));
            const context = canvas.getContext('2d');
            if (!context) {
                throw new Error('De browser kan geen afbeelding maken.');
            }
            context.fillStyle = '#fff';
            context.fillRect(0, 0, canvas.width, canvas.height);
            await pagina.render({ canvasContext: context, canvas, viewport: formaat }).promise;
            jpg = await new Promise((resolve, reject) => canvas.toBlob(
                blob => blob ? resolve(blob) : reject(new Error('De browser kon geen JPG maken.')),
                'image/jpeg',
                0.9
            ));
        } finally {
            await taak.destroy();
        }

        const gegevens = new FormData();
        gegevens.append('actie', 'flyer_opslaan');
        gegevens.append('activiteit_id', status.dataset.activiteitId);
        gegevens.append('csrf_token', status.dataset.csrfToken);
        gegevens.append('pdf_naam', status.dataset.pdfNaam);
        gegevens.append('pdf_hash', status.dataset.pdfHash);
        gegevens.append('flyer_jpg', jpg, 'flyer.jpg');
        const antwoord = await fetch(window.location.pathname, {
            method: 'POST',
            body: gegevens,
            credentials: 'same-origin',
        });
        if (!antwoord.headers.get('content-type')?.includes('application/json')) {
            throw new Error('De server gaf geen geldig antwoord. Controleer de beheersessie en uploadlimiet.');
        }
        const resultaat = await antwoord.json();
        if (!antwoord.ok || typeof resultaat.flyer !== 'string') {
            throw new Error(resultaat.fout || 'De server kon de JPG niet opslaan.');
        }
        status.textContent = 'Flyer gevonden: ' + resultaat.flyer;
        knop.disabled = false;
    } catch (fout) {
        console.error('Flyerconversie mislukt:', fout);
        status.textContent = 'PDF-flyer kon niet worden omgezet: ' + (fout instanceof Error ? fout.message : String(fout));
    }
})();
