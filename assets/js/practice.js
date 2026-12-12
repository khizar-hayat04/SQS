const loginForm = document.getElementById("login-form");
const roleInput = document.getElementById("role");
const identifierInput = document.getElementById("identifier");
const identifierLabel = document.getElementById("identifier-label");
const passwordInput = document.getElementById("password");
const togglePasswordButton = document.getElementById("toggle-password");
const formMessage = document.getElementById("form-message");

function updateIdentifierField() {
    const isStudent = roleInput.value === "student";
    identifierLabel.textContent = isStudent ? "SAP ID" : "Username or email";
    identifierInput.placeholder = isStudent ? "Enter your SAP ID" : "you@example.com";
}

roleInput.addEventListener("change", updateIdentifierField);
updateIdentifierField();

loginForm.addEventListener("submit", function (event) {
    const roleError = document.getElementById("role-error");
    const identifierError = document.getElementById("identifier-error");
    const passwordError = document.getElementById("password-error");
    const roleIsEmpty = roleInput.value === "";
    const identifierIsEmpty = identifierInput.value.trim() === "";
    const passwordIsEmpty = passwordInput.value === "";

    roleError.textContent = roleIsEmpty ? "Please select an account type." : "";
    identifierError.textContent = identifierIsEmpty ? "Please enter your account identifier." : "";
    passwordError.textContent = passwordIsEmpty ? "Please enter your password." : "";
    roleInput.setAttribute("aria-invalid", String(roleIsEmpty));
    identifierInput.setAttribute("aria-invalid", String(identifierIsEmpty));
    passwordInput.setAttribute("aria-invalid", String(passwordIsEmpty));
    formMessage.textContent = "";

    if (roleIsEmpty || identifierIsEmpty || passwordIsEmpty) {
        event.preventDefault();
        (roleIsEmpty ? roleInput : identifierIsEmpty ? identifierInput : passwordInput).focus();
        return;
    }
});

togglePasswordButton.addEventListener("click", function () {
    const passwordIsVisible = passwordInput.type === "text";
    passwordInput.type = passwordIsVisible ? "password" : "text";
    togglePasswordButton.textContent = passwordIsVisible ? "Show" : "Hide";
    togglePasswordButton.setAttribute("aria-label", passwordIsVisible ? "Show password" : "Hide password");
    togglePasswordButton.setAttribute("aria-pressed", String(!passwordIsVisible));
});
