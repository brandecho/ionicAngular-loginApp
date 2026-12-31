import { Capacitor } from '@capacitor/core';

/**
 * App configuration.
 *
 * The installed app and any https page must use the https API (phones and
 * browsers block plain http from them). Only a local http:// preview, such as
 * MAMP, uses the http address.
 */
const localPreview =
  !Capacitor.isNativePlatform() && typeof location !== 'undefined' && location.protocol === 'http:';

export const environment = {
  apiBaseUrl: localPreview ? 'http://api.myvipclubs.com/api' : 'https://api.myvipclubs.com/api',

  /**
   * Pushwoosh Application Code (XXXXX-XXXXX). Not a secret. Push stays off
   * until this is set. The secret API token belongs only in api/config.php.
   */
  pushwooshAppCode: '',
};
