const photoInput = document.querySelector("#photoInput");
const dropZone = document.querySelector("#dropZone");
const runButton = document.querySelector("#runButton");
const clearButton = document.querySelector("#clearButton");
const downloadButton = document.querySelector("#downloadButton");
const downloadZipButton = document.querySelector("#downloadZipButton");
const photoGrid = document.querySelector("#photoGrid");
const matchList = document.querySelector("#matchList");
const reportRows = document.querySelector("#reportRows");
const photoCount = document.querySelector("#photoCount");
const comparisonCount = document.querySelector("#comparisonCount");
const duplicateCount = document.querySelector("#duplicateCount");
const engineStatus = document.querySelector("#engineStatus");
const duplicateThreshold = document.querySelector("#duplicateThreshold");
const reviewThreshold = document.querySelector("#reviewThreshold");
const duplicateThresholdValue = document.querySelector("#duplicateThresholdValue");
const reviewThresholdValue = document.querySelector("#reviewThresholdValue");
const ignorePeople = document.querySelector("#ignorePeople");

const state = {
  photos: [],
  results: [],
  cvReady: false,
};

const markCvReady = () => {
  state.cvReady = true;
  engineStatus.textContent = "OpenCV ORB";
};

if (window.__opencvReady) {
  markCvReady();
}

window.addEventListener("opencv-ready", markCvReady);

setTimeout(() => {
  if (!state.cvReady) {
    engineStatus.textContent = "Browser fallback";
  }
}, 4500);

const clamp = (value, min, max) => Math.max(min, Math.min(max, value));
const percent = (value) => `${Math.round(value)}%`;
const ZIP_THRESHOLD = 70;

const formatBytes = (bytes) => {
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
};

const timestampZipName = () => {
  const now = new Date();
  const pad = (value) => String(value).padStart(2, "0");
  return `${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}${pad(now.getHours())}.zip`;
};

const safeZipName = (name, usedNames) => {
  const cleaned = name.replace(/[<>:"/\\|?*\x00-\x1F]/g, "_").trim() || "photo";
  if (!usedNames.has(cleaned)) {
    usedNames.add(cleaned);
    return cleaned;
  }

  const dotIndex = cleaned.lastIndexOf(".");
  const stem = dotIndex > 0 ? cleaned.slice(0, dotIndex) : cleaned;
  const extension = dotIndex > 0 ? cleaned.slice(dotIndex) : "";
  let index = 2;
  let candidate = `${stem}-${index}${extension}`;
  while (usedNames.has(candidate)) {
    index += 1;
    candidate = `${stem}-${index}${extension}`;
  }
  usedNames.add(candidate);
  return candidate;
};

const loadImage = (file) =>
  new Promise((resolve, reject) => {
    const img = new Image();
    img.onload = () => resolve(img);
    img.onerror = reject;
    img.src = URL.createObjectURL(file);
  });

const drawToCanvas = (img, width, height, source) => {
  const canvas = document.createElement("canvas");
  canvas.width = width;
  canvas.height = height;
  const ctx = canvas.getContext("2d", { willReadFrequently: true });
  const sx = source?.x ?? 0;
  const sy = source?.y ?? 0;
  const sw = source?.w ?? img.naturalWidth;
  const sh = source?.h ?? img.naturalHeight;
  ctx.drawImage(img, sx, sy, sw, sh, 0, 0, width, height);
  return canvas;
};

const imageData = (canvas) => canvas.getContext("2d", { willReadFrequently: true }).getImageData(0, 0, canvas.width, canvas.height);

const grayAt = (data, index) => data[index] * 0.299 + data[index + 1] * 0.587 + data[index + 2] * 0.114;

const hashBuffer = async (file) => {
  const buffer = await file.arrayBuffer();
  const digest = await crypto.subtle.digest("SHA-256", buffer);
  return [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, "0")).join("");
};

const dHash = (img, source) => {
  const canvas = drawToCanvas(img, 9, 8, source);
  const { data } = imageData(canvas);
  let bits = "";
  for (let y = 0; y < 8; y += 1) {
    for (let x = 0; x < 8; x += 1) {
      const left = grayAt(data, (y * 9 + x) * 4);
      const right = grayAt(data, (y * 9 + x + 1) * 4);
      bits += left > right ? "1" : "0";
    }
  }
  return bits;
};

const hammingSimilarity = (a, b) => {
  let same = 0;
  for (let i = 0; i < Math.min(a.length, b.length); i += 1) {
    if (a[i] === b[i]) same += 1;
  }
  return (same / Math.max(a.length, b.length)) * 100;
};

const tileHashes = (img) => {
  const w = img.naturalWidth;
  const h = img.naturalHeight;
  const regions = [
    { x: 0, y: 0, w, h },
    { x: w * 0.15, y: h * 0.15, w: w * 0.7, h: h * 0.7 },
    { x: 0, y: 0, w: w * 0.75, h: h * 0.75 },
    { x: w * 0.25, y: 0, w: w * 0.75, h: h * 0.75 },
    { x: 0, y: h * 0.25, w: w * 0.75, h: h * 0.75 },
    { x: w * 0.25, y: h * 0.25, w: w * 0.75, h: h * 0.75 },
    { x: 0, y: h * 0.15, w: w, h: h * 0.7 },
    { x: w * 0.15, y: 0, w: w * 0.7, h },
  ];
  return regions.map((region) => dHash(img, region));
};

const bestTileSimilarity = (a, b) => {
  let best = 0;
  for (const left of a) {
    for (const right of b) {
      best = Math.max(best, hammingSimilarity(left, right));
    }
  }
  return best;
};

const colorHistogram = (img) => {
  const canvas = drawToCanvas(img, 96, 96);
  const { data } = imageData(canvas);
  const bins = new Array(48).fill(0);
  for (let i = 0; i < data.length; i += 4) {
    bins[Math.floor(data[i] / 32)] += 1;
    bins[16 + Math.floor(data[i + 1] / 32)] += 1;
    bins[32 + Math.floor(data[i + 2] / 32)] += 1;
  }
  const total = data.length / 4;
  return bins.map((value) => value / total);
};

const edgeHistogram = (img) => {
  const canvas = drawToCanvas(img, 64, 64);
  const { data } = imageData(canvas);
  const bins = new Array(16).fill(0);
  for (let y = 1; y < 63; y += 1) {
    for (let x = 1; x < 63; x += 1) {
      const i = (y * 64 + x) * 4;
      const gx = grayAt(data, i + 4) - grayAt(data, i - 4);
      const gy = grayAt(data, i + 256) - grayAt(data, i - 256);
      const magnitude = Math.sqrt(gx * gx + gy * gy);
      if (magnitude > 22) {
        const cellX = Math.floor(x / 16);
        const cellY = Math.floor(y / 16);
        bins[cellY * 4 + cellX] += magnitude;
      }
    }
  }
  const max = Math.max(...bins, 1);
  return bins.map((value) => value / max);
};

const vectorSimilarity = (a, b) => {
  let diff = 0;
  for (let i = 0; i < a.length; i += 1) {
    diff += Math.abs(a[i] - b[i]);
  }
  return clamp((1 - diff / a.length) * 100, 0, 100);
};

const detectFaces = async (img) => {
  if (!("FaceDetector" in window)) return null;
  try {
    const detector = new FaceDetector({ fastMode: true, maxDetectedFaces: 50 });
    const faces = await detector.detect(img);
    return faces.length;
  } catch {
    return null;
  }
};

const analyzeFile = async (file, index) => {
  const img = await loadImage(file);
  const previewUrl = img.src;
  const sha256 = await hashBuffer(file);
  const fullHash = dHash(img);
  return {
    id: crypto.randomUUID(),
    index,
    file,
    name: file.name,
    size: file.size,
    width: img.naturalWidth,
    height: img.naturalHeight,
    previewUrl,
    sha256,
    img,
    fullHash,
    tileHashes: tileHashes(img),
    colorHistogram: colorHistogram(img),
    edgeHistogram: edgeHistogram(img),
    faces: await detectFaces(img),
  };
};

const getOrbSimilarity = (a, b) => {
  if (!state.cvReady || !window.cv || !cv.ORB) return null;

  let srcA;
  let srcB;
  let grayA;
  let grayB;
  let kpA;
  let kpB;
  let descA;
  let descB;
  let matcher;
  let matches;

  try {
    const canvasA = drawToCanvas(a.img, 640, 480);
    const canvasB = drawToCanvas(b.img, 640, 480);
    srcA = cv.imread(canvasA);
    srcB = cv.imread(canvasB);
    grayA = new cv.Mat();
    grayB = new cv.Mat();
    cv.cvtColor(srcA, grayA, cv.COLOR_RGBA2GRAY);
    cv.cvtColor(srcB, grayB, cv.COLOR_RGBA2GRAY);

    kpA = new cv.KeyPointVector();
    kpB = new cv.KeyPointVector();
    descA = new cv.Mat();
    descB = new cv.Mat();
    const orb = new cv.ORB(900);
    orb.detectAndCompute(grayA, new cv.Mat(), kpA, descA);
    orb.detectAndCompute(grayB, new cv.Mat(), kpB, descB);
    orb.delete();

    if (descA.empty() || descB.empty() || kpA.size() < 12 || kpB.size() < 12) return null;

    matcher = new cv.BFMatcher(cv.NORM_HAMMING, false);
    matches = new cv.DMatchVectorVector();
    matcher.knnMatch(descA, descB, matches, 2);

    let good = 0;
    for (let i = 0; i < matches.size(); i += 1) {
      const pair = matches.get(i);
      if (pair.size() >= 2) {
        const first = pair.get(0);
        const second = pair.get(1);
        if (first.distance < second.distance * 0.75) good += 1;
      }
    }

    const base = Math.min(kpA.size(), kpB.size());
    return clamp((good / Math.max(base * 0.22, 1)) * 100, 0, 100);
  } catch {
    return null;
  } finally {
    [srcA, srcB, grayA, grayB, kpA, kpB, descA, descB, matcher, matches].forEach((item) => item?.delete?.());
  }
};

const peopleScore = (a, b) => {
  if (a.faces === null || b.faces === null) return 100;
  const maxPeople = Math.max(a.faces, b.faces, 1);
  const diff = Math.abs(a.faces - b.faces);
  const penalty = ignorePeople.checked ? 8 : 22;
  return clamp(100 - (diff / maxPeople) * penalty * 5, 0, 100);
};

const resultLabel = (score) => {
  const duplicateLimit = Number(duplicateThreshold.value);
  const reviewLimit = Number(reviewThreshold.value);
  if (score >= duplicateLimit) return "Probable duplicate";
  if (score >= reviewLimit) return "Manual review";
  return "Different";
};

const comparePhotos = (a, b) => {
  const exact = a.sha256 === b.sha256 ? 100 : 0;
  const hash = hammingSimilarity(a.fullHash, b.fullHash);
  const crop = bestTileSimilarity(a.tileHashes, b.tileHashes);
  const color = vectorSimilarity(a.colorHistogram, b.colorHistogram);
  const edge = vectorSimilarity(a.edgeHistogram, b.edgeHistogram);
  const feature = getOrbSimilarity(a, b);
  const people = peopleScore(a, b);
  const featureScore = feature ?? (crop * 0.7 + edge * 0.3);
  const combined = exact === 100 ? 100 : crop * 0.32 + featureScore * 0.28 + hash * 0.16 + color * 0.14 + people * 0.1;
  const score = clamp(combined, 0, 100);
  const result = resultLabel(score);
  const reason = [
    exact === 100 ? "same file bytes" : null,
    crop >= 86 ? "strong crop match" : null,
    feature !== null && feature >= 72 ? "ORB features match" : null,
    feature === null ? "ORB unavailable, fallback used" : null,
    a.faces !== null && b.faces !== null && a.faces !== b.faces ? `face count differs ${a.faces} vs ${b.faces}` : null,
    color >= 84 ? "similar lighting/background color" : null,
  ]
    .filter(Boolean)
    .join("; ");

  return {
    aId: a.id,
    bId: b.id,
    a: a.name,
    b: b.name,
    score,
    result,
    exact,
    hash,
    crop,
    feature: feature ?? featureScore,
    people,
    reason: reason || "mixed visual evidence",
  };
};

const renderPhotos = () => {
  photoCount.textContent = state.photos.length;
  comparisonCount.textContent = state.photos.length > 1 ? (state.photos.length * (state.photos.length - 1)) / 2 : 0;
  runButton.disabled = state.photos.length < 2;
  clearButton.disabled = state.photos.length === 0;

  if (state.photos.length === 0) {
    photoGrid.innerHTML = '<div class="empty-state">Upload at least two photos to start validation.</div>';
    return;
  }

  photoGrid.innerHTML = state.photos
    .map(
      (photo) => `
        <article class="photo-card">
          <img src="${photo.previewUrl}" alt="${photo.name}" />
          <footer>
            <span class="file-name">
              <strong title="${photo.name}">${photo.name}</strong>
              <small>${photo.width} x ${photo.height} - ${formatBytes(photo.size)}</small>
            </span>
            <span class="face-pill">${photo.faces === null ? "Faces n/a" : `${photo.faces} faces`}</span>
          </footer>
        </article>
      `,
    )
    .join("");
};

const resultClass = (result) => {
  if (result === "Probable duplicate") return "result-duplicate";
  if (result === "Manual review") return "result-review";
  return "result-different";
};

const renderResults = () => {
  const sorted = [...state.results].sort((a, b) => b.score - a.score);
  const duplicates = sorted.filter((item) => item.result === "Probable duplicate");
  duplicateCount.textContent = duplicates.length;
  downloadButton.disabled = sorted.length === 0;
  downloadZipButton.disabled = getZipPhotos().length === 0;

  if (sorted.length === 0) {
    matchList.innerHTML = '<div class="empty-state">No comparison has been run yet.</div>';
    reportRows.innerHTML = '<tr><td class="empty-state" colspan="9">Run validation to generate the report.</td></tr>';
    return;
  }

  matchList.innerHTML = sorted
    .slice(0, 8)
    .map(
      (item) => `
        <article class="match-item ${item.result === "Probable duplicate" ? "duplicate" : ""}">
          <span class="match-copy">
            <strong title="${item.a} vs ${item.b}">${item.a} vs ${item.b}</strong>
            <small>${item.result}</small>
          </span>
          <span class="match-score">
            ${percent(item.score)}
            <span class="score-bar" aria-label="${percent(item.score)} similarity"><span style="width: ${item.score}%"></span></span>
          </span>
        </article>
      `,
    )
    .join("");

  reportRows.innerHTML = sorted
    .map(
      (item) => `
        <tr>
          <td>${item.a}</td>
          <td>${item.b}</td>
          <td><strong>${percent(item.score)}</strong></td>
          <td><span class="result-badge ${resultClass(item.result)}">${item.result}</span></td>
          <td>${percent(item.hash)}</td>
          <td>${percent(item.crop)}</td>
          <td>${percent(item.feature)}</td>
          <td>${percent(item.people)}</td>
          <td>${item.reason}</td>
        </tr>
      `,
    )
    .join("");
};

const handleFiles = async (files) => {
  const imageFiles = [...files].filter((file) => file.type.startsWith("image/"));
  if (imageFiles.length === 0) return;

  runButton.disabled = true;
  engineStatus.textContent = state.cvReady ? "Preparing" : "Fallback ready";

  const analyzed = [];
  for (const [index, file] of imageFiles.entries()) {
    engineStatus.textContent = `Reading ${index + 1}/${imageFiles.length}`;
    analyzed.push(await analyzeFile(file, state.photos.length + index));
  }

  state.photos.push(...analyzed);
  state.results = [];
  duplicateCount.textContent = "0";
  renderPhotos();
  renderResults();
  engineStatus.textContent = state.cvReady ? "OpenCV ORB" : "Browser fallback";
};

const runValidation = async () => {
  runButton.disabled = true;
  state.results = [];
  const results = [];
  let done = 0;
  const total = (state.photos.length * (state.photos.length - 1)) / 2;

  for (let i = 0; i < state.photos.length; i += 1) {
    for (let j = i + 1; j < state.photos.length; j += 1) {
      done += 1;
      engineStatus.textContent = `Comparing ${done}/${total}`;
      await new Promise((resolve) => setTimeout(resolve, 0));
      results.push(comparePhotos(state.photos[i], state.photos[j]));
    }
  }

  state.results = results;
  renderResults();
  runButton.disabled = false;
  engineStatus.textContent = state.cvReady ? "OpenCV ORB" : "Browser fallback";
};

const downloadCsv = () => {
  const headers = ["Photo A", "Photo B", "Similarity", "Result", "Hash", "Crop", "Feature", "People", "Reason"];
  const rows = state.results.map((item) => [
    item.a,
    item.b,
    percent(item.score),
    item.result,
    percent(item.hash),
    percent(item.crop),
    percent(item.feature),
    percent(item.people),
    item.reason,
  ]);
  const csv = [headers, ...rows]
    .map((row) => row.map((cell) => `"${String(cell).replaceAll('"', '""')}"`).join(","))
    .join("\n");
  const blob = new Blob([csv], { type: "text/csv;charset=utf-8" });
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = `photo-duplicate-report-${new Date().toISOString().slice(0, 10)}.csv`;
  link.click();
  URL.revokeObjectURL(url);
};

const getZipPhotos = () => {
  const selectedIds = new Set();
  state.results
    .filter((item) => item.score > ZIP_THRESHOLD)
    .forEach((item) => {
      selectedIds.add(item.aId);
      selectedIds.add(item.bId);
    });
  return state.photos.filter((photo) => selectedIds.has(photo.id));
};

const downloadZip = async () => {
  const photos = getZipPhotos();
  if (photos.length === 0) return;

  if (!window.JSZip) {
    engineStatus.textContent = "ZIP library unavailable";
    return;
  }

  downloadZipButton.disabled = true;
  engineStatus.textContent = `Zipping ${photos.length} files`;

  const zip = new JSZip();
  const usedNames = new Set();
  photos.forEach((photo) => {
    zip.file(safeZipName(photo.name, usedNames), photo.file);
  });

  const reportRowsForZip = state.results
    .filter((item) => item.score > ZIP_THRESHOLD)
    .map((item) => [item.a, item.b, percent(item.score), item.result, item.reason]);
  const csv = [["Photo A", "Photo B", "Similarity", "Result", "Reason"], ...reportRowsForZip]
    .map((row) => row.map((cell) => `"${String(cell).replaceAll('"', '""')}"`).join(","))
    .join("\n");
  zip.file("similarity-over-70-report.csv", csv);

  const blob = await zip.generateAsync({ type: "blob" });
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = timestampZipName();
  link.click();
  URL.revokeObjectURL(url);

  downloadZipButton.disabled = false;
  engineStatus.textContent = state.cvReady ? "OpenCV ORB" : "Browser fallback";
};

photoInput.addEventListener("change", (event) => handleFiles(event.target.files));

dropZone.addEventListener("dragover", (event) => {
  event.preventDefault();
  dropZone.classList.add("dragging");
});

dropZone.addEventListener("dragleave", () => dropZone.classList.remove("dragging"));

dropZone.addEventListener("drop", (event) => {
  event.preventDefault();
  dropZone.classList.remove("dragging");
  handleFiles(event.dataTransfer.files);
});

runButton.addEventListener("click", runValidation);
downloadButton.addEventListener("click", downloadCsv);
downloadZipButton.addEventListener("click", downloadZip);

clearButton.addEventListener("click", () => {
  state.photos.forEach((photo) => URL.revokeObjectURL(photo.previewUrl));
  state.photos = [];
  state.results = [];
  photoInput.value = "";
  duplicateCount.textContent = "0";
  renderPhotos();
  renderResults();
});

[duplicateThreshold, reviewThreshold].forEach((control) => {
  control.addEventListener("input", () => {
    duplicateThresholdValue.textContent = percent(Number(duplicateThreshold.value));
    reviewThresholdValue.textContent = percent(Number(reviewThreshold.value));
    if (state.results.length > 0) {
      state.results = state.results.map((item) => ({ ...item, result: resultLabel(item.score) }));
      renderResults();
    }
  });
});

ignorePeople.addEventListener("change", () => {
  if (state.photos.length > 1) runValidation();
});

renderPhotos();
renderResults();
