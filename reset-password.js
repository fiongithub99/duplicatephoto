const resetRequestForm = document.querySelector("#resetRequestForm");
const resetRequestMessage = document.querySelector("#resetRequestMessage");

resetRequestForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  resetRequestMessage.textContent = "Sending reset link...";
  resetRequestMessage.dataset.state = "pending";

  const formData = new FormData(resetRequestForm);
  const response = await fetch("/api/request-reset", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ email: formData.get("email") }),
  });
  const data = await response.json();

  resetRequestMessage.textContent = data.message || "Check your email for the reset link.";
  resetRequestMessage.dataset.state = response.ok ? "success" : "error";
});
