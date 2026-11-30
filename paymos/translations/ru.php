<?php
/**
 * Russian translations for Paymos PrestaShop module.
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
$_MODULE['<{paymos}prestashop>config_status_0b8764d3dc1a8f0ba45f7ab682e65766'] = 'URL вебхука';
$_MODULE['<{paymos}prestashop>config_status_2841f066e0cfa09453b4b9251261d09a'] = 'Подключение Paymos';
$_MODULE['<{paymos}prestashop>config_status_5b70762e5e171e87bae9df4d09c3b215'] = 'Paymos автоматически зарегистрировал этот URL вебхука для выбранного проекта. URL сверки по cron — дополнительная защита на случай пропущенных уведомлений; запускайте его на своём сервере, например раз в час.';
$_MODULE['<{paymos}prestashop>config_status_656a6828d7ef1bb791e42087c4b5ee6e'] = 'Ключ API';
$_MODULE['<{paymos}prestashop>config_status_6dde4cb5c8b3b8925969f1da80b53583'] = 'Активный режим';
$_MODULE['<{paymos}prestashop>config_status_7b277018e43d41bc445731092b91547d'] = 'Не подключено';
$_MODULE['<{paymos}prestashop>config_status_9e727fdd3aec8274f46685441900280d'] = 'Проект';
$_MODULE['<{paymos}prestashop>config_status_d7f6996a8c1e22bef502865739eec2cb'] = 'Откройте нужный проект в Paymos, нажмите «Подключить Paymos» выше и подтвердите этот магазин. Данные доступа Sandbox и Live передаются один раз, хранятся в зашифрованном виде и никогда не вводятся вручную.';
$_MODULE['<{paymos}prestashop>config_status_e3e6f5dab7f265fc3517f4885ac0b376'] = 'Безопасно подключено';
$_MODULE['<{paymos}prestashop>config_status_f1cde06b53c1881b0831ee789f911b60'] = 'URL сверки по cron';
$_MODULE['<{paymos}prestashop>payment_options_8d66211b3da1030e568ac8a4737bd64b'] = 'Оплатите заказ в USDT или USDC в одной из 13 сетей. Для завершения платежа вы перейдёте на защищённую страницу Paymos.';
$_MODULE['<{paymos}prestashop>paymos_10b54f9b45df616ebd6668171e6c2c54'] = 'Платёж Paymos проверяется. Статус заказа обновится автоматически после подтверждения транзакции в блокчейне.';
$_MODULE['<{paymos}prestashop>paymos_2652eec977dcb2a5aea85f5bec235b05'] = 'Sandbox';
$_MODULE['<{paymos}prestashop>paymos_c97e58f9b96b78fa8d8562b47d547be1'] = 'Модуль добавляет Paymos при оформлении заказа и показывает состояние оплаты в админке, а заказ отмечает оплаченным только после проверки платежа.';
$_MODULE['<{paymos}prestashop>paymos_3754b8e90822cfa8f1db514fb9e16c3c'] = 'Выберите корректный режим: Sandbox или Live.';
$_MODULE['<{paymos}prestashop>paymos_576efee13127ba0ce0c01db6786f3dd4'] = 'Подключите магазин к проекту, который сейчас выбран в Paymos. Официальные пакеты не содержат секретов мерчанта.';
$_MODULE['<{paymos}prestashop>paymos_650be61892bf690026089544abbd9d26'] = 'Режим';
$_MODULE['<{paymos}prestashop>paymos_6ab653b5770e0e30adddd8bcc4e8fa1b'] = 'Для Paymos нужен PHP 7.4 или новее.';
$_MODULE['<{paymos}prestashop>paymos_91533e3b193fd91d05e6d153dd3d293e'] = 'Paymos требует, чтобы адрес магазина работал по HTTPS. PrestaShop сообщает адрес http://, потому что в общих настройках магазина (Shop Parameters → General) отключён SSL. Включите там оба параметра SSL и подключитесь снова.';
$_MODULE['<{paymos}prestashop>paymos_938ebbf2c66a9f4a6308708c65525494'] = 'Удалить Paymos? История существующих заказов сохранится.';
$_MODULE['<{paymos}prestashop>paymos_955ad3298db330b5ee880c2c9e6f23a0'] = 'Live';
$_MODULE['<{paymos}prestashop>paymos_a196cee816955854d7660e7cab2cb8a0'] = 'Оплатить стейблкоинами (USDT / USDC)';
$_MODULE['<{paymos}prestashop>paymos_a53e73bd44d2beba4a775bcb951cd9e1'] = 'Настройки Paymos';
$_MODULE['<{paymos}prestashop>paymos_c9cc8cce247e49bae79f15173ce97354'] = 'Сохранить';
$_MODULE['<{paymos}prestashop>paymos_d9dcc28576db8073aac164a002d716da'] = 'Paymos';
$_MODULE['<{paymos}prestashop>paymos_f38f5974cdc23279ffe6d203641a8bdf'] = 'Настройки обновлены.';
$_MODULE['<{paymos}prestashop>pending_0ace0ad2bd7227de17d215484f304b0f'] = 'Платёж обрабатывается';
$_MODULE['<{paymos}prestashop>pending_0b3b3212253982d48e0c6f16d477f684'] = 'Мои заказы';
$_MODULE['<{paymos}prestashop>pending_13ba9cb83b1d0f383d8dd377e60f309a'] = 'Закрыли страницу оплаты слишком рано? Вы можете безопасно завершить оплату этого заказа.';
$_MODULE['<{paymos}prestashop>pending_273ee1bbd451517ea2c8952bbba670fc'] = 'Заказ нужно проверить';
$_MODULE['<{paymos}prestashop>pending_2bacb53089fec486bf8f97a7c0aecba9'] = 'Мы подтверждаем платёж Paymos в блокчейне. Страницу можно закрыть — заказ обновится автоматически сразу после подтверждения.';
$_MODULE['<{paymos}prestashop>pending_3ef8462276d0622307498c2dedeaea14'] = 'Не удалось начать оплату';
$_MODULE['<{paymos}prestashop>pending_6d3c7e0011df77c1a130e4efc67fd45a'] = 'Магазину нужно проверить этот заказ, прежде чем вы сможете продолжить оплату. Обратитесь в магазин.';
$_MODULE['<{paymos}prestashop>pending_945a9d7b3bff7232fdb7f019814cad5f'] = 'Продолжить оплату';
$_MODULE['<{paymos}prestashop>pending_b913dabf84a2fbeb711e6873210228b7'] = 'Номер заказа:';
$_MODULE['<{paymos}prestashop>pending_d4e101c14e8f8e2c3701d8fc67c4291d'] = 'Не удалось открыть страницу оплаты Paymos, поэтому списания не было. Вернитесь к оформлению заказа и попробуйте снова либо выберите другой способ оплаты.';
$_MODULE['<{paymos}prestashop>paymos_e5050ad155f18e449bb6ab8b1dc79b14'] = 'Запрос на возврат через Paymos отправлен. Статус:';
$_MODULE['<{paymos}prestashop>paymos_284d15eb50a111476fef8c0057de12c3'] = 'Результат запроса неизвестен. Проверьте список возвратов ниже, прежде чем повторить попытку.';
$_MODULE['<{paymos}prestashop>paymos_55c4803645a31ad0aabdd6b3ce411511'] = 'PrestaShop не смог сохранить подключение к Paymos. Нажмите «Connect Paymos» ещё раз.';
$_MODULE['<{paymos}prestashop>paymos_d79cf3f429596f77db95c65074663a54'] = 'Номер заказа:';
$_MODULE['<{paymos}prestashop>paymos_464ab3dd108e71952944b41614774592'] = 'Показать возвраты';
$_MODULE['<{paymos}prestashop>paymos_0baeef01cedb58ce49105878f75a6c4b'] = 'Возврат через Paymos сейчас недоступен для этого заказа. Если так со всеми заказами, переподключите модуль кнопкой «Connect Paymos» в настройках.';
$_MODULE['<{paymos}prestashop>paymos_3fca89c672304135513a54a615adac67'] = 'Возвраты через Paymos';
$_MODULE['<{paymos}prestashop>paymos_ac4181ba0546c662cd25e4f0302dfbda'] = 'Сумма полного возврата:';
$_MODULE['<{paymos}prestashop>paymos_626254b4d60062edce74dbae9f5f2dfd'] = 'Сумма возврата переплаты:';
$_MODULE['<{paymos}prestashop>paymos_362ee7b3e7634961aa1d5d3b4e1d4538'] = 'Получатель (отправитель первого платежа):';
$_MODULE['<{paymos}prestashop>paymos_38995d461e458baebc1faa96b64a0820'] = 'Запросить полный возврат';
$_MODULE['<{paymos}prestashop>paymos_9d96e8bf6f6894b85b04a102d3c6badf'] = 'Запросить возврат переплаты';
$_MODULE['<{paymos}prestashop>paymos_6ff346e545d15a1ca0e34e884fea145b'] = 'Не удалось загрузить список возвратов Paymos. Обновите страницу и попробуйте снова.';

$_MODULE['<{paymos}prestashop>paymos_a05cd9dc93bfe1982b7a03b94f88f408'] = 'Подключить Paymos';

$_MODULE['<{paymos}prestashop>paymos_b01f6623e7096991281c11ae42e0d1f8'] = 'Подключает этот адрес магазина к проекту, выбранному в Paymos.';

$_MODULE['<{paymos}prestashop>paymos_3a23dd39b73203c7acb8c6ed816c70ca'] = 'Подключите магазин к Paymos.';

$_MODULE['<{paymos}prestashop>paymos_16792b909c3ff4e12a43b97f78e6a497'] = 'Подключаем магазин…';

$_MODULE['<{paymos}prestashop>paymos_e4bebcb12ce5784e29a60791e70058c1'] = 'Ожидаем подтверждения. Код: ';

$_MODULE['<{paymos}prestashop>paymos_335bf8449e7be15614a69479f4127ae3'] = 'Открыть страницу подтверждения';

$_MODULE['<{paymos}prestashop>paymos_d94ea026a28480f0b82672d32ca6ff29'] = 'Браузер заблокировал вкладку подтверждения. ';

$_MODULE['<{paymos}prestashop>paymos_9612e7282b082a190e6b3f38c5286b89'] = ' Код: ';

$_MODULE['<{paymos}prestashop>paymos_b863b9e874093489a4bfa66b9a414960'] = 'Paymos рассчитает сумму перед отправкой возврата.';
