/*
 * Usato dai test PHP: legge un JPEG, scrive il PDF con il generatore VERO
 * dello strumento di oscuramento. node tests/js/make-raster-pdf.mjs in.jpg out.pdf
 */
import { readFileSync, writeFileSync } from 'node:fs';
import { buildRasterPdf } from '../../resources/js/lib/rasterPdf.js';

const [, , input, output, width, height] = process.argv;
const jpeg = new Uint8Array(readFileSync(input));

writeFileSync(output, buildRasterPdf([{ jpeg, width: Number(width), height: Number(height) }]));
