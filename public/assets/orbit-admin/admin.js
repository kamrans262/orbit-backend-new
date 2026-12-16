(() => {
  'use strict';
  // Detect the administrator's browser timezone, not the member's location.
  // A server-rendered selector also works when JavaScript is unavailable.
  const scheduleZone = document.querySelector('[data-campaign-timezone]');
  if (scheduleZone && /^https?:$/.test(window.location.protocol)) {
    const url = new URL(window.location.href);
    if (!url.searchParams.has('schedule_timezone')) {
      try {
        const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
        if (zone && zone !== scheduleZone.value &&
            Array.from(scheduleZone.options).some(option => option.value === zone)) {
          url.searchParams.set('schedule_timezone', zone);
          window.location.replace(url.toString());
        }
      } catch {
        // Keep the clearly labeled UTC fallback and manual selector.
      }
    }
  }
  const quickCampaign = document.querySelector('[data-quick-campaign]');
  if (quickCampaign) {
    const sponsorMode = quickCampaign.querySelector('[data-sponsor-mode]');
    const sponsor = quickCampaign.querySelector('[data-sponsor-select]');
    const creativeMode = quickCampaign.querySelector('[data-creative-mode]');
    const creative = quickCampaign.querySelector('[data-creative-select]');
    const syncFields = (attribute, mode) => {
      quickCampaign.querySelectorAll('[' + attribute + ']').forEach(group => {
        const active = group.getAttribute(attribute) === mode;
        group.hidden = !active;
        group.querySelectorAll('input,select,textarea').forEach(field => {
          field.disabled = !active;
          field.required = active && field.hasAttribute('data-required');
        });
      });
    };
    const syncCampaign = () => {
      const newSponsor = sponsorMode.value === 'new';
      const existingOption = creativeMode.querySelector('option[value="existing"]');
      existingOption.disabled = newSponsor;
      if (newSponsor) creativeMode.value = 'new';
      Array.from(creative.options).forEach(option => {
        const available = !option.value || (!newSponsor && option.dataset.sponsor === sponsor.value);
        option.hidden = !available;
        option.disabled = !available;
      });
      if (creative.selectedOptions[0]?.disabled) creative.value = '';
      syncFields('data-sponsor-fields', sponsorMode.value);
      syncFields('data-creative-fields', creativeMode.value);
    };
    [sponsorMode,sponsor,creativeMode].forEach(field => field.addEventListener('change', syncCampaign));
    syncCampaign();
  }
  const shell = document.querySelector('[data-shell]');
  const menuButton = document.querySelector('[data-menu]');
  const syncMenu = (expanded) => {
    shell?.classList.toggle('sidebar-open', expanded);
    menuButton?.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    menuButton?.setAttribute('aria-label', expanded ? 'Close navigation' : 'Open navigation');
  };
  const closeMenu = () => syncMenu(false);
  menuButton?.addEventListener('click', () => syncMenu(!shell?.classList.contains('sidebar-open')));
  document.querySelector('[data-scrim]')?.addEventListener('click', () => {
    closeMenu();
    menuButton?.focus();
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && shell?.classList.contains('sidebar-open')) {
      closeMenu();
      menuButton?.focus();
    }
  });
  window.matchMedia('(min-width: 901px)').addEventListener('change', closeMenu);
  document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      if (!window.confirm(form.dataset.confirm || 'Confirm this operation?')) event.preventDefault();
    });
  });
  // Real modal, not browser confirm(): typed confirmation and a reason.
  const deleteDialog = document.querySelector('#delete-user-dialog');
  const deleteForm = deleteDialog?.querySelector('[data-delete-user-form]');
  const deleteConfirm = deleteDialog?.querySelector('[data-delete-user-confirm]');
  const deleteSubmit = deleteDialog?.querySelector('[data-submit-delete-user]');
  const deleteReason = deleteDialog?.querySelector('textarea[name="reason"]');
  const syncDelete = () => {
    const reason = deleteReason?.value.trim() || '';
    const valid = deleteConfirm?.value === 'DELETE' && reason.length >= 10 && reason.length <= 500;
    if (deleteSubmit) deleteSubmit.disabled = !valid;
  };
  document.querySelector('[data-open-delete-user]')?.addEventListener('click', () => {
    deleteDialog?.showModal();
    deleteConfirm?.focus();
    syncDelete();
  });
  deleteDialog?.querySelector('[data-cancel-delete-user]')?.addEventListener('click', () => deleteDialog.close());
  deleteConfirm?.addEventListener('input', syncDelete);
  deleteReason?.addEventListener('input', syncDelete);
  deleteForm?.addEventListener('submit', (event) => {
    if (deleteConfirm?.value !== 'DELETE' || !deleteReason?.value.trim() ||
        deleteReason.value.trim().length < 10) {
      event.preventDefault();
      deleteReason?.reportValidity();
      deleteConfirm?.reportValidity();
    }
  });
  deleteDialog?.addEventListener('close', () => {
    deleteForm?.reset();
    syncDelete();
  });
  const json = document.querySelector('textarea[name="value_json"]');
  json?.addEventListener('blur', () => {
    try { JSON.parse(json.value); json.setCustomValidity(''); }
    catch { json.setCustomValidity('Enter valid JSON before publishing.'); }
  });
  json?.addEventListener('input', () => json.setCustomValidity(''));
})();
