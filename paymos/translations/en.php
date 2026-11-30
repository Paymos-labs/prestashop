<?php
/**
 * English translations for Paymos PrestaShop module.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

global $_MODULE;
$_MODULE = array();
$_MODULE['<{paymos}prestashop>config_status_0b8764d3dc1a8f0ba45f7ab682e65766'] = 'Webhook URL';
$_MODULE['<{paymos}prestashop>config_status_2841f066e0cfa09453b4b9251261d09a'] = 'Paymos connection';
$_MODULE['<{paymos}prestashop>config_status_5b70762e5e171e87bae9df4d09c3b215'] = 'Paymos registered this Webhook URL automatically for the selected project. The Reconcile cron URL is an optional safety net for missed callbacks — schedule it (e.g. hourly) from your host.';
$_MODULE['<{paymos}prestashop>config_status_656a6828d7ef1bb791e42087c4b5ee6e'] = 'API key';
$_MODULE['<{paymos}prestashop>config_status_6dde4cb5c8b3b8925969f1da80b53583'] = 'Active mode';
$_MODULE['<{paymos}prestashop>config_status_7b277018e43d41bc445731092b91547d'] = 'Not connected';
$_MODULE['<{paymos}prestashop>config_status_9e727fdd3aec8274f46685441900280d'] = 'Project';
$_MODULE['<{paymos}prestashop>config_status_d7f6996a8c1e22bef502865739eec2cb'] = 'Open the intended project in Paymos, then click Connect Paymos above and approve this store. Sandbox and Live credentials are delivered once, encrypted in this installation, and never entered manually.';
$_MODULE['<{paymos}prestashop>config_status_e3e6f5dab7f265fc3517f4885ac0b376'] = 'Connected securely';
$_MODULE['<{paymos}prestashop>config_status_f1cde06b53c1881b0831ee789f911b60'] = 'Reconcile cron URL';
$_MODULE['<{paymos}prestashop>payment_options_8d66211b3da1030e568ac8a4737bd64b'] = 'Pay in USDT or USDC across 13 networks. You will be redirected to the secure Paymos checkout to complete your payment.';
$_MODULE['<{paymos}prestashop>paymos_10b54f9b45df616ebd6668171e6c2c54'] = 'Your Paymos payment is being verified. This order will update automatically once the payment is confirmed on-chain.';
$_MODULE['<{paymos}prestashop>paymos_2652eec977dcb2a5aea85f5bec235b05'] = 'Sandbox';
$_MODULE['<{paymos}prestashop>paymos_c97e58f9b96b78fa8d8562b47d547be1'] = 'Add Paymos at checkout, track payment states in your back office, and accept orders after payment verification.';
$_MODULE['<{paymos}prestashop>paymos_3754b8e90822cfa8f1db514fb9e16c3c'] = 'Select a valid mode (Sandbox or Live).';
$_MODULE['<{paymos}prestashop>paymos_576efee13127ba0ce0c01db6786f3dd4'] = 'Connect this shop to the project currently selected in Paymos. Official packages contain no merchant secrets.';
$_MODULE['<{paymos}prestashop>paymos_650be61892bf690026089544abbd9d26'] = 'Mode';
$_MODULE['<{paymos}prestashop>paymos_6ab653b5770e0e30adddd8bcc4e8fa1b'] = 'Paymos requires PHP 7.4 or later.';
$_MODULE['<{paymos}prestashop>paymos_91533e3b193fd91d05e6d153dd3d293e'] = 'Paymos needs your shop URL to be HTTPS. PrestaShop is reporting an http:// address because SSL is disabled in Shop Parameters → General. Turn on both SSL settings there, then connect again.';
$_MODULE['<{paymos}prestashop>paymos_938ebbf2c66a9f4a6308708c65525494'] = 'Are you sure you want to uninstall Paymos? Your existing orders keep their history.';
$_MODULE['<{paymos}prestashop>paymos_955ad3298db330b5ee880c2c9e6f23a0'] = 'Live';
$_MODULE['<{paymos}prestashop>paymos_a196cee816955854d7660e7cab2cb8a0'] = 'Pay with stablecoins (USDT / USDC)';
$_MODULE['<{paymos}prestashop>paymos_a53e73bd44d2beba4a775bcb951cd9e1'] = 'Paymos settings';
$_MODULE['<{paymos}prestashop>paymos_c9cc8cce247e49bae79f15173ce97354'] = 'Save';
$_MODULE['<{paymos}prestashop>paymos_d9dcc28576db8073aac164a002d716da'] = 'Paymos';
$_MODULE['<{paymos}prestashop>paymos_f38f5974cdc23279ffe6d203641a8bdf'] = 'Settings updated.';
$_MODULE['<{paymos}prestashop>pending_0ace0ad2bd7227de17d215484f304b0f'] = 'Your payment is being processed';
$_MODULE['<{paymos}prestashop>pending_0b3b3212253982d48e0c6f16d477f684'] = 'View my orders';
$_MODULE['<{paymos}prestashop>pending_13ba9cb83b1d0f383d8dd377e60f309a'] = 'Did you close the payment page too soon? You can finish paying this order securely.';
$_MODULE['<{paymos}prestashop>pending_273ee1bbd451517ea2c8952bbba670fc'] = 'This order needs review';
$_MODULE['<{paymos}prestashop>pending_2bacb53089fec486bf8f97a7c0aecba9'] = 'We are confirming your Paymos payment on-chain. This page does not need to stay open — your order will update automatically as soon as the payment is confirmed.';
$_MODULE['<{paymos}prestashop>pending_3ef8462276d0622307498c2dedeaea14'] = 'We could not start your payment';
$_MODULE['<{paymos}prestashop>pending_6d3c7e0011df77c1a130e4efc67fd45a'] = 'The store needs to review this order before payment can continue. Please contact the store.';
$_MODULE['<{paymos}prestashop>pending_945a9d7b3bff7232fdb7f019814cad5f'] = 'Continue payment';
$_MODULE['<{paymos}prestashop>pending_b913dabf84a2fbeb711e6873210228b7'] = 'Order reference:';
$_MODULE['<{paymos}prestashop>pending_d4e101c14e8f8e2c3701d8fc67c4291d'] = 'Something went wrong while opening the Paymos checkout, so this order was not charged. Please return to checkout and try again, or choose another payment method.';
$_MODULE['<{paymos}prestashop>paymos_e5050ad155f18e449bb6ab8b1dc79b14'] = 'Refund requested through Paymos. Status:';
$_MODULE['<{paymos}prestashop>paymos_284d15eb50a111476fef8c0057de12c3'] = 'The refund request did not complete. Check the refunds listed below before you try again.';
$_MODULE['<{paymos}prestashop>paymos_55c4803645a31ad0aabdd6b3ce411511'] = 'PrestaShop could not save the Paymos connection. Click Connect Paymos to try again.';
$_MODULE['<{paymos}prestashop>paymos_d79cf3f429596f77db95c65074663a54'] = 'Order ID';
$_MODULE['<{paymos}prestashop>paymos_464ab3dd108e71952944b41614774592'] = 'Show refunds';
$_MODULE['<{paymos}prestashop>paymos_0baeef01cedb58ce49105878f75a6c4b'] = 'Refunds through Paymos are not available for this order right now. If this happens on every order, reconnect the module with Connect Paymos in its settings.';
$_MODULE['<{paymos}prestashop>paymos_3fca89c672304135513a54a615adac67'] = 'Paymos refunds';
$_MODULE['<{paymos}prestashop>paymos_ac4181ba0546c662cd25e4f0302dfbda'] = 'Full refund:';
$_MODULE['<{paymos}prestashop>paymos_626254b4d60062edce74dbae9f5f2dfd'] = 'Overpayment refund:';
$_MODULE['<{paymos}prestashop>paymos_362ee7b3e7634961aa1d5d3b4e1d4538'] = 'Recipient (sender of the first payment):';
$_MODULE['<{paymos}prestashop>paymos_38995d461e458baebc1faa96b64a0820'] = 'Refund in full';
$_MODULE['<{paymos}prestashop>paymos_9d96e8bf6f6894b85b04a102d3c6badf'] = 'Refund overpayment';
$_MODULE['<{paymos}prestashop>paymos_6ff346e545d15a1ca0e34e884fea145b'] = 'Paymos refunds could not be loaded. Reload the page to try again.';

$_MODULE['<{paymos}prestashop>paymos_a05cd9dc93bfe1982b7a03b94f88f408'] = 'Connect Paymos';

$_MODULE['<{paymos}prestashop>paymos_b01f6623e7096991281c11ae42e0d1f8'] = 'Connects this exact shop URL to the project currently selected in Paymos.';

$_MODULE['<{paymos}prestashop>paymos_3a23dd39b73203c7acb8c6ed816c70ca'] = 'Connect this store to Paymos.';

$_MODULE['<{paymos}prestashop>paymos_16792b909c3ff4e12a43b97f78e6a497'] = 'Starting secure connection…';

$_MODULE['<{paymos}prestashop>paymos_e4bebcb12ce5784e29a60791e70058c1'] = 'Waiting for approval. Code: ';

$_MODULE['<{paymos}prestashop>paymos_335bf8449e7be15614a69479f4127ae3'] = 'Open the approval page';

$_MODULE['<{paymos}prestashop>paymos_d94ea026a28480f0b82672d32ca6ff29'] = 'Your browser blocked the approval tab. ';

$_MODULE['<{paymos}prestashop>paymos_9612e7282b082a190e6b3f38c5286b89'] = ' Code: ';

$_MODULE['<{paymos}prestashop>paymos_b863b9e874093489a4bfa66b9a414960'] = 'Calculated by Paymos before the refund is sent.';
