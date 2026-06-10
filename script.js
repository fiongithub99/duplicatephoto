const uploadForm = document.querySelector("#uploadForm");
const fileInput = document.querySelector("#fileInput");
const fileList = document.querySelector("#fileList");
const fileTemplate = document.querySelector("#fileTemplate");
const fileCount = document.querySelector("#fileCount");
const clearButton = document.querySelector("#clearButton");
const userEmail = document.querySelector("#userEmail");
const logoutButton = document.querySelector("#logoutButton");

const currentUser = JSON.parse(localStorage.getItem("uploadCenterUser") || "null");

if (!currentUser) {
  window.location.href = "login.html";
}

userEmail.textContent = currentUser ? `Signed in as ${currentUser.email}` : "";

logoutButton.addEventListener("click", () => {
  localStorage.removeItem("uploadCenterUser");
  window.location.href = "login.html";
});

let uploadItems = [];
let nextId = 1;

const formatBytes = (bytes) => {
  if (bytes === 0) return "0 B";

  const units = ["B", "KB", "MB", "GB"];
  const unitIndex = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
  const value = bytes / 1024 ** unitIndex;

  return `${value.toFixed(value >= 10 || unitIndex === 0 ? 0 : 1)} ${units[unitIndex]}`;
};

const fileExtension = (fileName) => {
  const extension = fileName.split(".").pop();
  return extension && extension !== fileName ? extension.slice(0, 5).toUpperCase() : "FILE";
};

const updateCount = () => {
  const count = uploadItems.length;
  const active = uploadItems.filter((item) => item.status === "uploading").length;

  if (count === 0) {
    fileCount.textContent = "No files selected";
  } else if (active > 0) {
    fileCount.textContent = `${active} uploading, ${count} total`;
  } else {
    fileCount.textContent = `${count} file${count === 1 ? "" : "s"} complete`;
  }

  clearButton.disabled = count === 0;
};

const setStatus = (item, text, state) => {
  item.statusNode.textContent = text;
  item.statusNode.dataset.state = state;
};

const createFileCard = (item) => {
  const card = fileTemplate.content.firstElementChild.cloneNode(true);
  const preview = card.querySelector("[data-preview]");
  const name = card.querySelector("[data-name]");
  const meta = card.querySelector("[data-meta]");
  const progress = card.querySelector("[data-progress]");
  const removeButton = card.querySelector("[data-remove]");
  const statusNode = card.querySelector("[data-status]");

  card.dataset.id = item.id;
  name.textContent = item.file.name;
  meta.textContent = `${formatBytes(item.file.size)} - ${item.file.type || "Unknown type"}`;
  preview.textContent = fileExtension(item.file.name);

  if (item.file.type.startsWith("image/")) {
    const image = new Image();
    image.alt = "";
    image.src = URL.createObjectURL(item.file);
    image.addEventListener("load", () => URL.revokeObjectURL(image.src), { once: true });
    preview.textContent = "";
    preview.append(image);
  }

  removeButton.addEventListener("click", () => {
    if (item.xhr && item.status === "uploading") {
      item.xhr.abort();
    }

    uploadItems = uploadItems.filter((uploadItem) => uploadItem.id !== item.id);
    card.remove();
    updateCount();
  });

  item.card = card;
  item.nameNode = name;
  item.progress = progress;
  item.statusNode = statusNode;

  setStatus(item, "Waiting to upload", "pending");
  fileList.append(card);
};

const uploadFile = (item) => {
  const formData = new FormData();
  const xhr = new XMLHttpRequest();

  formData.append("files", item.file);
  item.xhr = xhr;
  item.status = "uploading";
  setStatus(item, "Uploading to local uploads folder", "pending");
  updateCount();

  xhr.upload.addEventListener("progress", (event) => {
    if (!event.lengthComputable) return;

    const percent = Math.round((event.loaded / event.total) * 100);
    item.progress.style.width = `${percent}%`;
  });

  xhr.addEventListener("load", () => {
    if (xhr.status < 200 || xhr.status >= 300) {
      item.status = "error";
      setStatus(item, "Upload failed", "error");
      updateCount();
      return;
    }

    const response = JSON.parse(xhr.responseText);
    const savedName = response.files?.[0]?.savedName || item.file.name;
    const downloadLink = document.createElement("a");

    downloadLink.href = `/uploads/${encodeURIComponent(savedName)}`;
    downloadLink.download = savedName;
    downloadLink.textContent = item.file.name;
    item.nameNode.textContent = "";
    item.nameNode.append(downloadLink);

    item.status = "done";
    item.progress.style.width = "100%";
    setStatus(item, `Saved in uploads/${savedName}`, "success");
    updateCount();
  });

  xhr.addEventListener("error", () => {
    item.status = "error";
    setStatus(item, "Upload failed", "error");
    updateCount();
  });

  xhr.addEventListener("abort", () => {
    item.status = "error";
    setStatus(item, "Upload canceled", "error");
    updateCount();
  });

  xhr.open("POST", "/upload");
  xhr.send(formData);
};

const addFiles = (files) => {
  Array.from(files).forEach((file) => {
    const item = {
      file,
      id: nextId,
      status: "pending",
      xhr: null,
    };

    nextId += 1;
    uploadItems.push(item);
    createFileCard(item);
    uploadFile(item);
  });

  updateCount();
};

fileInput.addEventListener("change", (event) => {
  addFiles(event.target.files);
  fileInput.value = "";
});

["dragenter", "dragover"].forEach((eventName) => {
  uploadForm.addEventListener(eventName, (event) => {
    event.preventDefault();
    uploadForm.classList.add("is-dragging");
  });
});

["dragleave", "drop"].forEach((eventName) => {
  uploadForm.addEventListener(eventName, (event) => {
    event.preventDefault();
    uploadForm.classList.remove("is-dragging");
  });
});

uploadForm.addEventListener("drop", (event) => {
  addFiles(event.dataTransfer.files);
});

clearButton.addEventListener("click", () => {
  uploadItems.forEach((item) => {
    if (item.xhr && item.status === "uploading") {
      item.xhr.abort();
    }
  });

  uploadItems = [];
  fileList.innerHTML = "";
  updateCount();
});

updateCount();
