export function serializeSvgElement(
    el: SVGSVGElement | null,
    width: number,
    height: number,
): string | null {
    if (!el) {
        return null;
    }

    const clone = el.cloneNode(true) as SVGSVGElement;
    clone.setAttribute('xmlns', 'http://www.w3.org/2000/svg');
    clone.setAttribute('width', String(width));
    clone.setAttribute('height', String(height));
    clone.removeAttribute('class');

    const serializer = new XMLSerializer();

    return `<?xml version="1.0" encoding="UTF-8"?>\n${serializer.serializeToString(clone)}`;
}

export function downloadBlob(blob: Blob, filename: string): void {
    const url = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = filename;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    setTimeout(() => URL.revokeObjectURL(url), 0);
}

export async function rasterizeSvgToPngBlob(
    markup: string,
    width: number,
    height: number,
    scale = 2,
): Promise<Blob> {
    const svgBlob = new Blob([markup], {
        type: 'image/svg+xml;charset=utf-8',
    });
    const svgUrl = URL.createObjectURL(svgBlob);

    try {
        const img = await new Promise<HTMLImageElement>((resolve, reject) => {
            const image = new Image();
            image.onload = () => resolve(image);
            image.onerror = () => reject(new Error('Failed to decode SVG'));
            image.src = svgUrl;
        });

        const canvas = document.createElement('canvas');
        canvas.width = width * scale;
        canvas.height = height * scale;

        const ctx = canvas.getContext('2d');

        if (!ctx) {
            throw new Error('Canvas 2D context unavailable');
        }

        ctx.clearRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(img, 0, 0, canvas.width, canvas.height);

        const pngBlob = await new Promise<Blob | null>((resolve) => {
            canvas.toBlob((res) => resolve(res), 'image/png');
        });

        if (!pngBlob) {
            throw new Error('Canvas PNG export failed');
        }

        return pngBlob;
    } finally {
        URL.revokeObjectURL(svgUrl);
    }
}
