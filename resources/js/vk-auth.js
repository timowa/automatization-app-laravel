const root = document.getElementById('vk-auth');

if (root) {
    initializeVkAuth(root);
}

function initializeVkAuth(container) {
    const button = document.getElementById('vk-auth-button');
    const status = document.getElementById('vk-auth-status');
    const form = document.getElementById('agent-token-form');
    const sdk = window.VKIDSDK;

    if (!button || !status || !form) return;

    const showStatus = (message, isError = false) => {
        status.textContent = message;
        status.classList.toggle('text-red-600', isError);
        status.classList.toggle('text-green-700', !isError);
    };

    if (!sdk) {
        showStatus('Не удалось загрузить VK ID. Обновите страницу или воспользуйтесь ручным подключением.', true);
        return;
    }

    try {
        sdk.Config.init({
            app: Number(container.dataset.appId),
            redirectUrl: container.dataset.redirectUrl,
            scope: container.dataset.scope || '',
            mode: sdk.ConfigAuthMode.InNewWindow,
            responseMode: sdk.ConfigResponseMode.Callback,
        });
    } catch {
        showStatus('Не удалось настроить подключение VK ID. Проверьте настройки приложения.', true);
        return;
    }

    button.disabled = false;
    showStatus('');

    button.addEventListener('click', async () => {
        if (button.disabled) return;
        button.disabled = true;
        let saved = false;

        try {
            showStatus('Подтвердите подключение в окне ВКонтакте.');
            const authorization = await sdk.Auth.login();
            if (!authorization?.code || !authorization?.device_id) {
                throw new Error('Incomplete authorization response');
            }

            showStatus('Сохраняем доступ…');
            const token = await sdk.Auth.exchangeCode(authorization.code, authorization.device_id);
            if (!token?.access_token || !token?.user_id) {
                throw new Error('Incomplete token response');
            }

            // Existing endpoint accepts OAuth fragment parameters in the POST body.
            // Never navigate to this URL or expose the token in an input or log.
            const fragment = new URLSearchParams({
                access_token: token.access_token,
                user_id: String(token.user_id),
            });
            if (token.email) fragment.set('email', token.email);

            const body = new FormData();
            body.set('_token', form.querySelector('[name="_token"]').value);
            body.set('link', `https://oauth.vk.com/blank.html#${fragment}`);

            const response = await fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body,
            });
            const result = await response.json();
            if (!response.ok || result.success !== true) {
                showStatus('Не удалось сохранить доступ. Обновите страницу и повторите подключение.', true);
                return;
            }

            saved = true;
            showStatus('ВКонтакте подключён. Доступ агента сохранён.');
            if (result.redirect) window.location.assign(result.redirect);
        } catch {
            showStatus('Подключение не завершено. Разрешите всплывающее окно и повторите попытку. Если ошибка повторяется, проверьте настройки VK ID.', true);
        } finally {
            button.disabled = saved;
        }
    });
}
