const newPasswordForm = document.querySelector("#newPasswordForm");
const newPasswordMessage = document.querySelector("#newPasswordMessage");
const token = new URLSearchParams(window.location.search).get("token");

if (!token) {
  newPasswordForm.hidden = true;
  newPasswordMessage.textContent = "Reset link is missing a token.";
  newPasswordMessage.dataset.state = "error";
}

newPasswordForm.addEventListener("submit", async (event) => {
  event.preventDefault();

  const formData = new FormData(newPasswordForm);
  const password = formData.get("password");
  const confirmPassword = formData.get("confirmPassword");

  if (password !== confirmPassword) {
    newPasswordMessage.textContent = "Passwords do not match.";
    newPasswordMessage.dataset.state = "error";
    return;
  }

  newPasswordMessage.textContent = "Saving password...";
  newPasswordMessage.dataset.state = "pending";

  const response = await fetch("/api/reset-password", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ token, password }),
  });
  const data = await response.json();

  newPasswordMessage.textContent = data.message || "Password has been reset.";
  newPasswordMessage.dataset.state = response.ok ? "success" : "error";

  if (response.ok) {
    setTimeout(() => {
      window.location.href = "login.html";
    }, 1200);
  }
});
