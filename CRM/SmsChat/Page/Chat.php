<?php
declare(strict_types = 1);

use CRM_SmsChat_ExtensionUtil as E;

/**
 * The SMS Chat tab body (civicrm/contact/view/sms_chat).
 *
 * Core's contact-summary tabs load this page as an AJAX snippet (CRM.loadPage
 * with snippet=json). The page is one <sms-chat> custom element (Chat.tpl)
 * plus the bundle that defines it; the element mounts itself when the panel
 * HTML is inserted and unmounts when it is removed.
 *
 * In snippet mode the bundle goes to the 'ajax-snippet' region as a script
 * URL: CRM_Core_Page::addAjaxResources moves script URLs from that region into
 * the response's scriptUrls, and crm.ajax.js adds each URL to the page only
 * once. That path skips 'esm' resources, so the bundle is an IIFE.
 *
 * Unlike addScriptFile, addScriptUrl does not scan the file for ts() strings,
 * so the bundle's strings are added here (core's cached scanner, the same one
 * addScriptFile uses).
 */
class CRM_SmsChat_Page_Chat extends CRM_Core_Page {

  public function run(): void {
    $contactId = CRM_Utils_Request::retrieve('cid', 'Positive', $this, TRUE);

    // Same gate the contact summary itself uses; the API layer re-checks
    // everything this page's data calls do.
    if (!CRM_Contact_BAO_Contact_Permission::allow((int) $contactId, CRM_Core_Permission::VIEW)) {
      CRM_Core_Error::statusBounce(E::ts('You do not have permission to view this contact.'));
    }

    CRM_Utils_System::setTitle(E::ts('SMS Chat'));
    $this->assign('smschatContactId', (int) $contactId);

    $region = CRM_Core_Resources::isAjaxMode() ? 'ajax-snippet' : 'html-header';
    $bundle = E::path('dist/smschat.js');
    if (file_exists($bundle)) {
      $resources = Civi::resources();
      $resources->addScriptUrl($resources->getUrl(E::LONG_NAME, 'dist/smschat.js', TRUE), ['region' => $region]);
      $resources->addString(Civi::service('resources.js_strings')->get(E::LONG_NAME, $bundle, 'text/javascript'), E::LONG_NAME);
      $this->assign('smschatBundleMissing', FALSE);
    }
    else {
      // dist/ is committed; the bundle is missing only if it was deleted or
      // left out of a package, or a build failed after clearing dist/.
      Civi::log()->error('sms_chat: dist/smschat.js is missing, so the SMS Chat tab cannot load. Build it with "cd ui && npm ci && npm run build", or reinstall the extension.');
      $this->assign('smschatBundleMissing', TRUE);
    }

    parent::run();
  }

}
