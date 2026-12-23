(function () {
    'use strict';

    var pickerApiPromise = null;

    function loadScript(src) {
        return new Promise(function (resolve, reject) {
            var existing = document.querySelector('script[data-gdrs-script="' + src + '"]');
            if (existing) {
                if (existing.dataset.loaded === '1') {
                    resolve();
                } else {
                    existing.addEventListener('load', function () { resolve(); });
                    existing.addEventListener('error', function () { reject(new Error('No se pudo cargar ' + src)); });
                }
                return;
            }
            var script = document.createElement('script');
            script.src = src;
            script.async = true;
            script.dataset.gdrsScript = src;
            script.onload = function () {
                script.dataset.loaded = '1';
                resolve();
            };
            script.onerror = function () {
                reject(new Error('No se pudo cargar ' + src));
            };
            document.head.appendChild(script);
        });
    }

    function loadPickerApi() {
        if (window.google && window.google.picker) {
            return Promise.resolve();
        }
        if (pickerApiPromise) {
            return pickerApiPromise;
        }
        pickerApiPromise = new Promise(function (resolve, reject) {
            var run = function () {
                if (!window.gapi) {
                    reject(new Error('Google API no está disponible.'));
                    return;
                }
                window.gapi.load('picker', {
                    callback: function () {
                        if (window.google && window.google.picker) {
                            resolve();
                        } else {
                            reject(new Error('Google Picker no se inicializó.'));
                        }
                    },
                    onerror: function () {
                        reject(new Error('No se pudo cargar Google Picker.'));
                    }
                });
            };
            if (window.gapi) {
                run();
            } else {
                loadScript('https://apis.google.com/js/api.js').then(run).catch(reject);
            }
        });
        return pickerApiPromise;
    }

    function setStatus(el, message, kind) {
        if (!el) {
            return;
        }
        el.textContent = message;
        el.classList.remove('text-success', 'text-danger', 'text-muted');
        if (kind === 'success') {
            el.classList.add('text-success');
        } else if (kind === 'error') {
            el.classList.add('text-danger');
        } else {
            el.classList.add('text-muted');
        }
    }

    function postJson(url, data) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: new URLSearchParams(data)
        }).then(function (response) {
            return response.json().catch(function () {
                return { ok: false, error: 'Respuesta no válida del servidor (HTTP ' + response.status + ').' };
            }).then(function (payload) {
                if (!response.ok || !payload.ok) {
                    throw new Error(payload.error || ('Error HTTP ' + response.status));
                }
                return payload;
            });
        });
    }

    function openPicker(button, statusEl) {
        var tokenUrl = button.getAttribute('data-picker-token-url');
        var saveUrl = button.getAttribute('data-picker-save-url');
        var csrf = button.getAttribute('data-csrf') || '';
        if (!tokenUrl || !saveUrl) {
            setStatus(statusEl, 'No se configuraron las URLs del Picker.', 'error');
            return;
        }
        button.disabled = true;
        setStatus(statusEl, 'Solicitando acceso a Google Drive...', 'muted');

        var tokenParams = {};
        if (csrf !== '') {
            tokenParams._glpi_csrf_token = csrf;
        }

        postJson(tokenUrl, tokenParams).then(function (tokenData) {
            return loadPickerApi().then(function () {
                var pickerNs = window.google.picker;
                var view = new pickerNs.DocsView(pickerNs.ViewId.FOLDERS);
                if (typeof view.setIncludeFolders === 'function') {
                    view.setIncludeFolders(true);
                }
                if (typeof view.setSelectFolderEnabled === 'function') {
                    view.setSelectFolderEnabled(true);
                }
                if (typeof view.setMimeTypes === 'function') {
                    view.setMimeTypes('application/vnd.google-apps.folder');
                }

                var sharedView = null;
                if (view && typeof view.setEnableDrives === 'function') {
                    sharedView = new pickerNs.DocsView(pickerNs.ViewId.FOLDERS);
                    if (typeof sharedView.setIncludeFolders === 'function') {
                        sharedView.setIncludeFolders(true);
                    }
                    if (typeof sharedView.setSelectFolderEnabled === 'function') {
                        sharedView.setSelectFolderEnabled(true);
                    }
                    if (typeof sharedView.setMimeTypes === 'function') {
                        sharedView.setMimeTypes('application/vnd.google-apps.folder');
                    }
                    sharedView.setEnableDrives(true);
                    if (typeof sharedView.setLabel === 'function') {
                        sharedView.setLabel('Unidades compartidas');
                    }
                }

                var builder = new pickerNs.PickerBuilder()
                    .addView(view)
                    .setOAuthToken(tokenData.access_token)
                    .setDeveloperKey(tokenData.api_key)
                    .setAppId(tokenData.app_id)
                    .setOrigin(tokenData.origin || window.location.origin)
                    .setCallback(function (pickerData) {
                        var action = pickerData[pickerNs.Response.ACTION];
                        if (action === pickerNs.Action.CANCEL) {
                            setStatus(statusEl, 'Selección cancelada.', 'muted');
                            return;
                        }
                        if (action !== pickerNs.Action.PICKED) {
                            return;
                        }
                        var docs = pickerData[pickerNs.Response.DOCUMENTS] || [];
                        if (!docs.length) {
                            setStatus(statusEl, 'No se recibió ninguna carpeta.', 'error');
                            return;
                        }
                        var doc = docs[0];
                        var folderId = doc[pickerNs.Document.ID];
                        var folderName = doc[pickerNs.Document.NAME] || '';
                        var mimeType = doc[pickerNs.Document.MIME_TYPE] || '';
                        if (mimeType !== '' && mimeType !== 'application/vnd.google-apps.folder') {
                            setStatus(statusEl, 'El elemento seleccionado no es una carpeta.', 'error');
                            return;
                        }
                        setStatus(statusEl, 'Verificando carpeta seleccionada...', 'muted');

                        var saveParams = {
                            folder_id: folderId,
                            folder_name: folderName
                        };
                        if (csrf !== '') {
                            saveParams._glpi_csrf_token = csrf;
                        }
                        postJson(saveUrl, saveParams).then(function () {
                            setStatus(statusEl, 'Carpeta guardada correctamente. Recargando...', 'success');
                            window.location.reload();
                        }).catch(function (error) {
                            setStatus(statusEl, error.message, 'error');
                        });
                    });

                if (
                    pickerNs.Feature
                    && pickerNs.Feature.SUPPORT_DRIVES
                    && typeof builder.enableFeature === 'function'
                ) {
                    try {
                        builder.enableFeature(pickerNs.Feature.SUPPORT_DRIVES);
                    } catch (e) {
                        // La versión del Picker puede no soportar la característica.
                    }
                }

                if (sharedView) {
                    builder.addView(sharedView);
                }

                var picker = builder.build();
                picker.setVisible(true);
                setStatus(statusEl, '', 'muted');
            });
        }).catch(function (error) {
            setStatus(statusEl, error.message, 'error');
        }).finally(function () {
            button.disabled = false;
        });
    }

    function copyValue(button) {
        var targetId = button.getAttribute('data-copy-target');
        var target = targetId ? document.getElementById(targetId) : null;
        var value = target ? (target.value || target.textContent || '') : (button.getAttribute('data-copy-value') || '');
        if (!value) {
            return;
        }
        var original = button.textContent;
        var done = function (ok) {
            button.textContent = ok ? 'Copiado' : 'No se pudo copiar';
            setTimeout(function () {
                button.textContent = original;
            }, 2000);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(value).then(function () { done(true); }).catch(function () { done(false); });
        } else {
            done(false);
        }
    }

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!target || !target.closest) {
            return;
        }

        var pickButton = target.closest('#gdrs-pick-folder');
        if (pickButton) {
            event.preventDefault();
            var statusEl = document.getElementById('gdrs-picker-status');
            openPicker(pickButton, statusEl);
            return;
        }

        var copyButton = target.closest('[data-copy-target],[data-copy-value]');
        if (copyButton) {
            event.preventDefault();
            copyValue(copyButton);
        }
    });
})();
