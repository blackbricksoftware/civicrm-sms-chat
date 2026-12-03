import { defineCustomElement } from 'vue';
import SmsChat from './SmsChat.ce.vue';
import { removeLegacyKeys } from './lib/lineStore.js';

// The bundle runs once per page (CiviCRM's AJAX loader adds a script URL only
// once), but the define is guarded anyway. Each <sms-chat> mounts itself when
// its HTML is inserted and unmounts when it is removed.
if (!customElements.get('sms-chat')) {
  customElements.define('sms-chat', defineCustomElement(SmsChat));
  try {
    removeLegacyKeys(window.localStorage);
  }
  catch (e) {
    // Storage unavailable.
  }
}
