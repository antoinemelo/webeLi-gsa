'use strict';

(() => {
    const password = document.getElementById('login-password');
    const toggle = document.querySelector('.password-entry button');
    const label = toggle.querySelector('span');

    function reveal(visible) {
        password.type = visible ? 'text' : 'password';
        label.textContent = toggle.title = visible ? 'Masquer le mot de passe' : 'Afficher le mot de passe';
    }

    toggle.title = label.textContent;
    toggle.hidden = false;
    toggle.addEventListener('click', () => reveal(password.type === 'password'));
    password.form.addEventListener('submit', () => reveal(false));
    window.addEventListener('pagehide', () => reveal(false));
})();
