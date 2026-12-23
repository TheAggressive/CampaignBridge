import domReady from '@wordpress/dom-ready';

interface GeneralSettingsConfig {
  unsaved: string;
  saving: string;
  resetConfirm: string;
}

declare global {
  interface Window {
    campaignbridgeGeneralSettings?: GeneralSettingsConfig;
  }
}

domReady(() => {
  const config = window.campaignbridgeGeneralSettings;
  const form = document.querySelector<HTMLFormElement>(
    '.campaignbridge-general__main > form'
  );
  if (!config || !form) return;

  const status = form.querySelector<HTMLElement>(
    '.campaignbridge-general__save-status'
  );
  form.addEventListener('input', () => {
    if (status) {
      status.textContent = config.unsaved;
      status.classList.add('is-dirty');
    }
  });
  form.addEventListener('submit', () => {
    if (status) status.textContent = config.saving;
  });

  document
    .querySelector<HTMLFormElement>('[data-reset-settings]')
    ?.addEventListener('submit', event => {
      if (!window.confirm(config.resetConfirm)) event.preventDefault();
    });
});
