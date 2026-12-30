'use strict';
/**
 * Stateless face analysis. Receives one image, returns measurements. It stores
 * nothing and makes no accept/reject decision: WordPress owns the policy.
 */
const http = require('http');
const path = require('path');
const crypto = require('crypto');
const sharp = require('sharp');
const tf = require('@tensorflow/tfjs');
const wasm = require('@tensorflow/tfjs-backend-wasm');
const faceapi = require('@vladmandic/face-api/dist/face-api.node-wasm.js');

const TOKEN = process.env.FACE_SERVICE_TOKEN || '';
const PORT = Number(process.env.PORT || 3000);
const MAX_BYTES = 6 * 1024 * 1024;
const MAX_SIDE = 800;

if (TOKEN.length < 16) {
  console.error('FACE_SERVICE_TOKEN must be set (16+ characters)');
  process.exit(1);
}

function authorised(req) {
  const given = crypto.createHash('sha256').update(String(req.headers['x-face-token'] || '')).digest();
  const want = crypto.createHash('sha256').update(TOKEN).digest();
  return crypto.timingSafeEqual(given, want);
}

function readBody(req) {
  return new Promise((resolve, reject) => {
    const chunks = [];
    let size = 0;
    req.on('data', (c) => {
      size += c.length;
      if (size > MAX_BYTES) { reject(Object.assign(new Error('too large'), { status: 413 })); req.destroy(); return; }
      chunks.push(c);
    });
    req.on('end', () => resolve(Buffer.concat(chunks)));
    req.on('error', reject);
  });
}

async function analyse(buffer) {
  let raw;
  try {
    raw = await sharp(buffer, { limitInputPixels: 40e6 }).rotate()
      .resize({ width: MAX_SIDE, height: MAX_SIDE, fit: 'inside', withoutEnlargement: true })
      .removeAlpha().toColourspace('srgb').raw().toBuffer({ resolveWithObject: true });
  } catch (e) {
    throw Object.assign(new Error('unreadable image'), { status: 422 });
  }
  const { width, height, channels } = raw.info;
  const tensor = tf.tensor3d(new Uint8Array(raw.data), [height, width, channels], 'int32');
  try {
    const found = await faceapi
      .detectAllFaces(tensor, new faceapi.SsdMobilenetv1Options({ minConfidence: 0.4, maxResults: 10 }))
      .withFaceLandmarks().withFaceDescriptors();
    if (!found.length) return { faces: 0 };

    const area = (f) => f.detection.box.width * f.detection.box.height;
    found.sort((a, b) => area(b) - area(a));
    const main = found[0];
    const p = main.landmarks.positions;

    // Position of the nose tip between the two jaw edges: 0.5 is frontal. In an
    // un-mirrored photo it rises when subjects turn to their own left.
    const jaw = p[16].x - p[0].x;
    const yaw = jaw > 1 ? (p[30].x - p[0].x) / jaw : 0.5;

    return {
      // Ignore small bystanders behind the subject.
      faces: found.filter((f) => area(f) > area(main) * 0.25).length,
      score: main.detection.score,
      size: main.detection.box.width / width,
      yaw,
      descriptor: Array.from(main.descriptor),
    };
  } finally {
    tensor.dispose();
  }
}

function send(res, status, body) {
  res.writeHead(status, { 'content-type': 'application/json', 'cache-control': 'no-store' });
  res.end(JSON.stringify(body));
}

async function main() {
  wasm.setWasmPaths(path.join(path.dirname(require.resolve('@tensorflow/tfjs-backend-wasm/package.json')), 'dist') + path.sep);
  await faceapi.tf.setBackend('wasm');
  await faceapi.tf.ready();
  const models = path.join(path.dirname(require.resolve('@vladmandic/face-api/package.json')), 'model');
  await Promise.all([
    faceapi.nets.ssdMobilenetv1.loadFromDisk(models),
    faceapi.nets.faceLandmark68Net.loadFromDisk(models),
    faceapi.nets.faceRecognitionNet.loadFromDisk(models),
  ]);

  http.createServer(async (req, res) => {
    if (req.method === 'GET' && req.url === '/health') return send(res, 200, { ok: true });
    if (req.method !== 'POST' || req.url !== '/analyze') return send(res, 404, { error: 'not found' });
    if (!authorised(req)) return send(res, 401, { error: 'unauthorised' });
    try {
      send(res, 200, await analyse(await readBody(req)));
    } catch (e) {
      if (!e.status) console.error(e);
      if (!res.headersSent && !res.destroyed) send(res, e.status || 500, { error: e.status ? e.message : 'analysis failed' });
    }
  }).listen(PORT, () => console.log(`face service on :${PORT} (${faceapi.tf.getBackend()})`));
}

main().catch((e) => { console.error(e); process.exit(1); });
