const passwordToggle = document.querySelector('[data-password-toggle]');

if (passwordToggle instanceof HTMLButtonElement) {
    const passwordInput = document.getElementById(passwordToggle.getAttribute('aria-controls') ?? '');

    if (passwordInput instanceof HTMLInputElement) {
        passwordToggle.addEventListener('click', () => {
            const shouldShowPassword = passwordInput.type === 'password';

            passwordInput.type = shouldShowPassword ? 'text' : 'password';
            passwordToggle.textContent = shouldShowPassword ? 'Hide' : 'Show';
            passwordToggle.setAttribute('aria-pressed', String(shouldShowPassword));
        });
    }
}
