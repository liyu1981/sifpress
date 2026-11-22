import { readFileSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const sharpPath = process.env.SHARP_PATH || 'sharp';
const sharp = require(sharpPath);

const icon = readFileSync(new URL('./icon.svg', import.meta.url));
const maskable = readFileSync(new URL('./icon-maskable.svg', import.meta.url));

const targets = [
  ['icon-192.png', icon, 192],
  ['icon-512.png', icon, 512],
  ['icon-maskable-512.png', maskable, 512],
  ['icon-180.png', maskable, 180],
];

for (const [name, svg, size] of targets) {
  const png = await sharp(svg, { density: 1536 })
    .resize(size, size)
    .png({ compressionLevel: 9, palette: true, colours: 32, quality: 92, effort: 10 })
    .toBuffer();

  writeFileSync(new URL(`./${name}`, import.meta.url), png);
  console.log(name, png.length, 'bytes');
}
