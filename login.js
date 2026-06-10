const loginForm = document.querySelector("#loginForm");
const loginMessage = document.querySelector("#loginMessage");

loginForm.addEventListener("submit", async (event) => {
  event.preventDefault();
  loginMessage.textContent = "Signing in...";
  loginMessage.dataset.state = "pending";

  const formData = new FormData(loginForm);
  const response = await fetch("/api/login", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({
      email: formData.get("email"),
      password: formData.get("password"),
    }),
  });

  const data = await response.json();

  if (!response.ok) {
    loginMessage.textContent = data.message || "Login failed.";
    loginMessage.dataset.state = "error";
    return;
  }

  localStorage.setItem("uploadCenterUser", JSON.stringify(data));
  window.location.href = "index.html";
});
