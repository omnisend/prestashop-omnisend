/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License version 3.0
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 *
 * @author    PrestaRock
 * @copyright 2008-2026 PrestaRock
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 */

var maxTries = 5;
var counter = 0;
var prev = 0;
var error = false;

function syncContacts() {
    var path = 'contacts';
    displayWarningMessage(null, path);
    $.ajax({
        type: 'POST',
        url: omnisendSyncEndpoint,
        data: 'endpoint=' + path,
        dataType: 'json',
        success: function (jsonData) {
            counter++;
            if (!error) {
                if (!jsonData['done']) {
                    error = checkError(path, jsonData);
                    syncContacts();
                    displayWarningMessage(jsonData, path);
                } else {
                    counter = 0;
                    syncSubscribers();
                }
            }
        }
    });
}

function syncSubscribers() {
    var path = 'subscribers';
    displayWarningMessage(null, path);
    $.ajax({
        type: 'POST',
        url: omnisendSyncEndpoint,
        data: 'endpoint=' + path,
        dataType: 'json',
        success: function (jsonData) {
            counter++;
            if (!error) {
                if (!jsonData['done']) {
                    error = checkError(path, jsonData);
                    syncSubscribers();
                    displayWarningMessage(jsonData, 'categories');
                } else {
                    counter = 0;
                    syncCategories();
                }
            }
        }
    });
}

function syncCategories() {
    var path = 'categories';
    displayWarningMessage(null, path);
    $.ajax({
        type: 'POST',
        url: omnisendSyncEndpoint,
        data: 'endpoint=' + path,
        dataType: 'json',
        success: function (jsonData) {
            counter++;
            if (!error) {
                if (!jsonData['done']) {
                    error = checkError(path, jsonData);
                    syncCategories();
                    displayWarningMessage(jsonData, path);
                } else {
                    counter = 0;
                    syncProducts();
                }
            }
        }
    });
}

function syncProducts() {
    var path = 'products';
    displayWarningMessage(null, path);
    $.ajax({
        type: 'POST',
        url: omnisendSyncEndpoint,
        data: 'endpoint=' + path,
        dataType: 'json',
        success: function (jsonData) {
            counter++;
            if (!error) {
                if (!jsonData['done']) {
                    error = checkError(path, jsonData);
                    syncProducts();
                    displayWarningMessage(jsonData, path);
                } else {
                    counter = 0;
                    syncOrders();
                }
            }
        }
    });
}

function syncOrders() {
    var path = 'orders';
    displayWarningMessage(null, path);
    $.ajax({
        type: 'POST',
        url: omnisendSyncEndpoint,
        data: 'endpoint=' + path,
        dataType: 'json',
        success: function (jsonData) {
            counter++;
            if (!error) {
                if (!jsonData['done']) {
                    error = checkError(path, jsonData);
                    syncOrders(true);
                    displayWarningMessage(jsonData, path);
                } else {
                    $('#warning').fadeOut(1000);
                    displaySuccessMessage();
                    $.ajax({
                        type: 'POST',
                        url: omnisendSyncEndpoint,
                        data: 'endpoint=finished',
                    });
                }
            }
        }
    });
}

function checkError(path, jsonData) {
    if (counter >= maxTries && prev == jsonData['totalSynced']) {
        displayErrorMessage(path);
        return true;
    } else {
        prev = jsonData['totalSynced'];
    }
}

function displayWarningMessage(jsonData, path) {
    var message = 'We are syncing your store\'s data <b> Please DO NOT close this window until further notice. </b><br>';
    var submessage = jsonData == null
        ? ' Syncing <b>' + path + '</b>...'
        : ' Syncing <b>' + path + '</b> ' + jsonData['totalSynced'] + ' out of ' + jsonData['total'];

    $('#warning').html('' + message + submessage).fadeIn(1000);
}

function displaySuccessMessage() {
    var message = 'Done! Your store was successfully synced with Omnisend. You may now close this window.';
    $('#success').html(message).fadeIn(1000);
}

function displayErrorMessage(path) {
    var message = 'There has been an error while syncing ' + path + '.';
    $('#warning').fadeOut(1000);
    $('#error').html(message).fadeIn(1000);
}
