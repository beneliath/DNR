'use strict';

const fs = require('node:fs');
const crypto = require('node:crypto');
const {crc32} = require('node:zlib');
const {capture_dpi: captureDpi} = require('./guide-settings.json');
const deviceScaleFactor = captureDpi / 96;

function captureMetadata(file, png, details) {
 const density=Buffer.alloc(21);
 density.writeUInt32BE(9,0);
 density.write('pHYs',4,'ascii');
 density.writeUInt32BE(Math.round(captureDpi/0.0254),8);
 density.writeUInt32BE(Math.round(captureDpi/0.0254),12);
 density[16]=1;
 density.writeUInt32BE(crc32(density.subarray(4,17)),17);
 // Add physical density without decoding or recompressing any screenshot pixels.
 const chunks=[png.subarray(0,33),density];
 for(let offset=33;offset<png.length;){
  const end=offset+12+png.readUInt32BE(offset);
  if(png.toString('ascii',offset+4,offset+8)!=='pHYs')chunks.push(png.subarray(offset,end));
  offset=end;
 }
 const tagged=Buffer.concat(chunks);
 fs.writeFileSync(file,tagged);
 return {...details,dpi:captureDpi,native_pixels:[png.readUInt32BE(16),png.readUInt32BE(20)],
  sha256:crypto.createHash('sha256').update(tagged).digest('hex')};
}

module.exports = {captureDpi, deviceScaleFactor, captureMetadata};
