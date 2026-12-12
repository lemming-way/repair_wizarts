<?php

ini_set( 'display_errors', 0 );

$out = call_user_func(function() {
  // нужные константы
  $car_lock_name = 'F6qD_car_insertion_lock';
  $account_lock_name = 'F6qD_account_insertion_lock';

  $chat_recipient_type = 31;
  $message_regular = 1;
  $message_system = 31;
  $message_audio = 32;
  $message_file = 33;
  $message_dispute = 34;

  $currency = 'RUB';
  $payment_service_yookassa = 1;
  $payment_method_cash = 1;
  $payment_method_card = 2;
  $account_status_active = 1;
  $account_status_blocked = 2;

  $transaction_type_deposit = 1;
  $transaction_type_withdraw = 2;
  $transaction_type_reserve = 3;
  $transaction_type_unreserve = 4;
  $transaction_type_payment = 5;
  $transaction_type_commission = 6;
  $transaction_type_refund = 7;
  $transaction_type_transfer = 8;

  $transaction_status_pending = 1;
  $transaction_status_completed = 2;
  $transaction_status_failed = 3;

  /********************************************************************
                         Вспомогательные функции
  ********************************************************************/

  $in_transaction = false;

  $die = function($code, $message) use(&$in_transaction) {
    if ($in_transaction) {
      $result = @query('ROLLBACK');
      $in_transaction = false;
    }
    json_exit("$code", 'error', $message);
  };

  $base64url_encode = function($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
  };

  // Обработка входных данных и данных авторизации
  $get_context = function() {
    if (!defined('UID')) throw new Exception('Cannot find user ID', 401);
    if (isset($_SESSION[UID])) {
      if (!is_numeric($_SESSION[UID])) throw new Exception('Cannot find user ID', 401);
      $current_user_id = intval($_SESSION[UID]);
      if ($current_user_id < 0 || $current_user_id != $_SESSION[UID]) throw new Exception('Cannot find user ID', 401);
    }
    else {
      $current_user_id = 0;
    }
    $current_user_role = $current_user_id && isset($_SESSION['id_role']) ? intval($_SESSION['id_role']) : 0;
    $active_role = isset($this->id_role) ? intval($this->id_role) : $current_user_role;
    if ($current_user_role === 2 && $active_role === 1) $current_user_role = 1;
    //~ $current_user_status = $_SESSION['id_verification_status'];

    if (!isset( $_REQUEST['s_t_data'] )) throw new Exception('No data', 400);

    $data = json_decode($_REQUEST['s_t_data'], true);
    if (json_last_error() !== JSON_ERROR_NONE) throw new Exception('Bad JSON', 400);
    if (!isset( $data['action'] )) throw new Exception('No action', 400);
    $action = $data['action'];
    unset( $data['action'] );

    $files = [];
    if (!empty($_FILES)) {
      foreach ($_FILES as $name => $file) {
        if (is_array($file['error'])) {
          $tmp_arr = [];
          $keys = array_keys($file['error']);
          sort($keys, SORT_NUMERIC);
          foreach ($keys as $i) {
            // Проверяем нет ли лишних индексов или других нарушений в структуре данных
            if (!is_int($file['error'][$i])) throw new Exception('Bad data', 400);
            if ($file['error'][$i] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'][$i])) {
              throw new Exception("File upload error ({$file['error'][$i]}).", 400);
            }
            $tmp_arr[] = [
              'name' => $file['name'][$i],
              'type' => $file['type'][$i],
              'size' => $file['size'][$i],
              'tmp_name' => $file['tmp_name'][$i],
              'error' => $file['error'][$i]
            ];
          }
          $files[$name] = $tmp_arr;
        }
        else {
          if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new Exception("File upload error ($file[error]).", 400);
          }
          $files[$name] = $file;
        }
      }
    }

    $data['u_id'] = $current_user_id;
    $data['u_role'] = $current_user_role;

    return [
      'u_id' => $current_user_id,
      'u_role' => $current_user_role,
      'action' => $action,
      'data' => $data,
      'files' => $files
    ];
  };

  // Умное экранирование строк с учётом числовых и булевых значений
  $sql_escape = function($value) {
    if (is_null($value)) {
      return 'NULL';
    }
    elseif (is_bool($value)) {
      return $value ? 1 : 0;
    }
    else {
      $value = real_escape_string($value);
      if (!is_numeric($value) || !is_finite($value)) $value = "'$value'";
      return $value;
    }
  };

  $errno_db = function() {
    global $link;
    return mysqli_errno($link);
  };

  // Выполнение SQL запроса с подстановкой переменных и возвратом полученного результата
  $query = function($sql, $data, $options = []) use($sql_escape, $errno_db) {
    if (!$sql) return null;
    if (isset($options['json_fields']) && is_array($options['json_fields'])) {
      $json_fields = $options['json_fields'];
    }
    else {
      $json_fields = [];
    }
    if (isset($options['numeric_fields']) && is_array($options['numeric_fields'])) {
      $numeric_fields = $options['numeric_fields'];
    }
    else {
      $numeric_fields = [];
    }

    foreach ($data as &$value) {
      if (is_array($value)) {
        if ($value === []) {
          $value = "''";
          continue;
        }
        elseif (array_keys($value) === range(0, count($value) - 1)) {
          $escaped = [];
          foreach ($value as $item) {
            if (is_array($item)) break;
            $escaped[] = $sql_escape($item);
          }
          if (count($escaped) === count($value)) {
            $value = join(',', $escaped);
            continue;
          }
        }
        $value = $sql_escape(json_encode($value, JSON_UNESCAPED_UNICODE + JSON_UNESCAPED_SLASHES));
      }
      else {
        $value = $sql_escape($value);
      }
    }
    unset($value);
    $sql = preg_replace_callback(
      '/\'(?:[^\'\\\\]+|\\\\.)*\'(*SKIP)(*FAIL)|"(?:[^"\\\\]+|\\\\.)*"(*SKIP)(*FAIL)|`(?:[^`]*)`(*SKIP)(*FAIL)|:([A-Za-z_][A-Za-z0-9_]*)/',
      function($matches) use($data) {
        if (!isset( $data[$matches[1]] )) {
          throw new Exception("Variable not set: $matches[1]", 400);
        }
        return $data[$matches[1]];
      },
      $sql
    );

    $result = @query($sql);
    if (!$result) {
      $err = error_db();
      $errno = $errno_db();
      if (!$err) $err = 'MySQL error';
      if (!$errno) $errno = 500;
      throw new Exception($err, $errno);
    }

    if ($result === true) {
      $ret = [ 'rows' => affected_rows() ];
      $last_id = insert_id();
      if ($last_id > 0) {
        $ret['id'] = $last_id;
      }
    }
    else {
      $ret = [];
      while ($row = fetch_assoc($result)) {
        if ($json_fields || $numeric_fields) {
          foreach ($row as $key => $value) {
            if (!is_null($value)) {
              if ($json_fields && in_array($key, $json_fields)) {
                $decoded_json = json_decode($value, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                  throw new Exception("Failed to decode JSON field '$key': " . json_last_error_msg(), 500);
                }
                $row[$key] = $decoded_json;
              }
              elseif ($numeric_fields && in_array($key, $numeric_fields)) {
                $row[$key] = +$value;
              }
            }
          }
        }
        if (count(array_keys($row)) === 1) $ret[] = array_values($row)[0];
        else $ret[] = $row;
      }
    }

    return $ret;
  };

  // Выполнение SQL запроса для получения одной строки результата
  $query_one = function($sql, $data, $options = []) use($query) {
    $result = $query($sql, $data, $options);
    if (isset($result[0])) return $result[0];
    else return null;
  };

  $query_transaction = function() use(&$in_transaction, $errno_db) {
    if ($in_transaction) return;
    $result = @query('START TRANSACTION');
    if (!$result) {
      $err = error_db();
      $errno = $errno_db();
      if (!$err) $err = 'MySQL error';
      if (!$errno) $errno = 500;
      throw new Exception($err, $errno);
    }
    $in_transaction = true;
  };

  $query_commit = function() use(&$in_transaction, $errno_db) {
    if (!$in_transaction) return;
    $result = @query('COMMIT');
    if (!$result) {
      $err = error_db();
      $errno = $errno_db();
      if (!$err) $err = 'MySQL error';
      if (!$errno) $errno = 500;
      throw new Exception($err, $errno);
    }
    $in_transaction = false;
  };

  // Запрос к YooKassa
  $yookassa_call = function($method, $type, $payload, $idempotence = '') {
    if ($type === 'payments') {
      $url = !empty(taxi::$data_private['site_constants']['yookassa_payment_url']['value']) ? trim(taxi::$data_private['site_constants']['yookassa_payment_url']['value']) : '';
      $shopid = !empty(taxi::$data_private['site_constants']['yookassa_shopid_key']['value']) ? trim(taxi::$data_private['site_constants']['yookassa_shopid_key']['value']) : '';
      $secret = !empty(taxi::$data_private['site_constants']['yookassa_secret_key']['value']) ? trim(taxi::$data_private['site_constants']['yookassa_secret_key']['value']) : '';
    }
    elseif ($type === 'payouts') {
      $url = !empty(taxi::$data_private['site_constants']['yookassa_payout_url']['value']) ? trim(taxi::$data_private['site_constants']['yookassa_payout_url']['value']) : '';
      $shopid = !empty(taxi::$data_private['site_constants']['yookassa_agentid_key']['value']) ? trim(taxi::$data_private['site_constants']['yookassa_agentid_key']['value']) : '';
      $secret = !empty(taxi::$data_private['site_constants']['yookassa_agentid_secret_key']['value']) ? trim(taxi::$data_private['site_constants']['yookassa_agentid_secret_key']['value']) : '';
    }
    else return [];

    if ($url === '' || $secret === '' || $shopid === '') throw new Exception('Bad site data.', 500);

    $method = strtoupper($method);
    if ($method !== 'POST') $url .= $payload;

    $curl = curl_init();
    $curlopt = [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_URL => $url,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_USERPWD => "$shopid:$secret",
      CURLOPT_POST => ($method === 'POST'),
      CURLOPT_HTTPHEADER =>
        $idempotence ? [
          'Content-Type: application/json',
          "Idempotence-Key: $idempotence",
        ] :
        [ 'Content-Type: application/json' ],
      CURLOPT_CAINFO => $_SERVER['DOCUMENT_ROOT'] . ROOT_URL . 'config/cacert.pem',
      CURLOPT_TIMEOUT => 30,
      CURLOPT_CONNECTTIMEOUT => 10
    ];
    if ($method === 'POST') $curlopt[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    curl_setopt_array($curl, $curlopt);
    $response = curl_exec($curl);
    $curl_err = curl_error($curl);
    $http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($response === false || $response === '') {
      throw new Exception('YooKassa connection error' . ($curl_err ? ": $curl_err." : '.'), 502);
    }

    $decoded = json_decode($response, true);
    if (!is_array($decoded)) throw new Exception('YooKassa error: bad JSON.', 502);

    $error = null;
    if ($http_code >= 400 || (isset($decoded['type']) && $decoded['type'] === 'error')) {
      $error = '';
      if (isset($decoded['type']) && $decoded['type'] === 'error') {
        if (!empty($decoded['description'])) $error = $decoded['description'];
        elseif (!empty($decoded['code'])) $error = $decoded['code'];
      }
      if (!$error) $error = $http_code >= 400 ? $http_code : 'unknown error';
    }

    return [ 'raw' => $response, 'decoded' => $decoded, 'error' => $error ];
  };

  $yookassa_dispatch_payout = function($t_id, $outer_id, $status, $response, $decoded, $error = '')
  use(
    $query_transaction, $query, $query_one, $query_commit, $payment_service_yookassa, $transaction_type_withdraw,
    $transaction_status_pending, $transaction_status_completed, $transaction_status_failed
  ) {
    $query_transaction();
    $result = $query_one(
      'SELECT `from`,`t`.`sum`,`t`.`currency`,`commission`,`total_sum`,JSON_VALUE(`t`.`json`,\'$.id_outer\') AS `outer_id`,' .
        '`id_transaction_status`,`id_transaction_type` ' .
      'FROM `transaction` `t` ' .
      'JOIN `currency_account` ON `id_currency_account`=`from` ' .
      'WHERE `id_transaction`=:id AND JSON_VALUE(`t`.`json`,\'$.id_payment_service\')=:yookassa ' .
      'FOR UPDATE',
      [ 'id' => $t_id, 'yookassa' => $payment_service_yookassa ],
      [ 'numeric_fields' => ['from', 'sum', 'commission', 'total_sum', 'id_transaction_status', 'id_transaction_type'] ]
    );
    if (!$result) throw new Exception('Transaction not found.', 400);
    if ($outer_id && $result['outer_id'] && $outer_id !== $result['outer_id']) throw new Exception('Payout ID mismatch.', 400);
    if ($result['id_transaction_type'] !== $transaction_type_withdraw) throw new Exception('Invalid transaction type.', 400);

    $account_id = $result['from'];
    $old_status = $result['id_transaction_status'];
    $old_outer_id = $result['outer_id'];
    $amount = floatval($result['sum']);
    $net_amount = floatval($result['total_sum']);
    $currency = $result['currency'];
    $commission = $result['commission'];

    if ($old_status === $transaction_status_pending && $status !== $transaction_status_pending) {
      if ($status === $transaction_status_completed) {
        if (!isset($decoded['amount']['value']) || empty($decoded['amount']['currency'])) {
          $status = $old_status;
          if (!$error) $error = 'Bad amount data';
        }
        elseif (strtoupper($decoded['amount']['currency']) !== strtoupper($currency)) {
          $status = $old_status;
          if (!$error) $error = 'Currency mismatch';
        }
        else {
          if ($net_amount !== floatval($decoded['amount']['value'])) {
            $net_amount = floatval($decoded['amount']['value']);
            $amount = round($net_amount / (1 - $commission / 100), 2);
          }
          $result = $query(
            'UPDATE `currency_account` SET `reserved`=`reserved`-:amount,`last_edit_user`=NULL,' .
              '`last_edit_int_timestamp`=UNIX_TIMESTAMP() ' .
            'WHERE `id_currency_account`=:id',
            [ 'id' => $account_id, 'amount' => $amount ]
          );
          if (empty($result['rows'])) throw new Exception('Database error.', 500);
        }
      }
      elseif ($status === $transaction_status_failed) {
        $result = $query(
          'UPDATE `currency_account` SET `sum`=`sum`+:amount,`reserved`=`reserved`-:amount,`last_edit_user`=NULL,' .
            '`last_edit_int_timestamp`=UNIX_TIMESTAMP() ' .
          'WHERE `id_currency_account`=:id',
          [ 'id' => $account_id, 'amount' => $amount ]
        );
        if (empty($result['rows'])) throw new Exception('Database error.', 500);
      }
    }

    $json_vars = [];
    $add_error = !!$error;
    if (isset($decoded) && is_array($decoded)) {
      $log_object =
        "'timestamp',DATE_FORMAT(UTC_TIMESTAMP(),'%Y-%m-%dT%H:%i:%sZ')," .
        "'response',CAST(:response AS JSON)";
      if ($add_error) {
        $log_object .= ",'error',:error";
        $add_error = false;
      }
      $json_vars[] = "'log',JSON_ARRAY(JSON_OBJECT($log_object))";
    }
    if ($add_error) {
      $json_vars[] = "'error',:error";
    }
    if ($json_vars) {
      $json_vars = join(',', $json_vars);
      $json = "JSON_MERGE_PRESERVE(`json`,JSON_OBJECT($json_vars))";
    }
    else $json = '';
    if ($outer_id && !$old_outer_id) {
      if (!$json) $json = '`json`';
      $json = "JSON_SET($json,'$.id_outer',:outerId)";
    }
    if ($json) $set_json = "`json`=$json,";
    else $set_json = '';

    if ($set_json || $status !== $old_status) {
      $result = $query(
        'UPDATE `transaction` ' .
        'SET `sum`=:sum,`total_sum`=:total,`id_transaction_status`=:status,' .
          $set_json . '`last_edit_user`=NULL,`last_edit_int_timestamp`=UNIX_TIMESTAMP() ' .
        'WHERE `id_transaction`=:id',
        [
          'sum' => $amount, 'total' => $net_amount, 'status' => $status, 'response' => isset($response) ? $response : '',
          'error' => $error, 'outerId' => $outer_id, 'id' => $t_id
        ]
      );
      if (empty($result['rows'])) throw new Exception('Database error.', 500);
    }
    $query_commit();
  };

  if (isset($_GET['source']) && $_GET['source'] === 'yookassa') {
    // Вебхуки YooKassa обрабатываются здесь

    $die_with_status = function($status = 400) {
      // json_exit всегда возвращает статус 200, поэтому для вебхуков не используем
      // Содержимое ответа YooKassa игнорирует, можно ничего не передавать
      http_response_code($status);
      exit;
    };

    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') $die_with_status(400);

    $content = json_decode($raw, true);
    if (!is_array($content)) $die_with_status(400);
    if (
      empty($content['type']) || $content['type'] !== 'notification' ||
      empty($content['event']) ||
      empty($content['object']) || !is_array($content['object'])
    ) $die_with_status(400);

    try {
      list ($type, $status) = explode('.', $content['event']);
      switch ($type) {
        case 'payment':
          $object = $content['object'];
          if (empty($content['object']['id'])) $die_with_status(400);

          $outer_id = $content['object']['id'];

          // Вебхук может вызвать кто угодно. Не доверяем ему, а запрашиваем объект напрямую у юкассы
          $result = $yookassa_call('GET', 'payments', "/$outer_id");
          $response = $result['raw'];
          $decoded = $result['decoded'];
          if (
            !empty($result['error']) ||
            empty($decoded['id']) || $decoded['id'] !== $outer_id ||
            empty($decoded['metadata']['transaction'])
          ) $die_with_status(500);

          $error = '';
          if (empty($decoded['amount']['currency']) || !isset($decoded['amount']['value'])) $error = 'Bad amount data';

          $t_id = intval($decoded['metadata']['transaction']);

          $query_transaction();
          $result = $query_one(
            'SELECT `to`,`t`.`sum`,`t`.`currency`,`commission`,`total_sum`,`id_transaction_status`,`id_transaction_type` ' .
            'FROM `transaction` `t` ' .
            'JOIN `currency_account` ON `id_currency_account`=`to` ' .
            'WHERE `id_transaction`=:id AND JSON_VALUE(`t`.`json`,\'$.id_payment_service\')=:yookassa ' .
              'AND JSON_VALUE(`t`.`json`,\'$.id_outer\')=:outerId '.
            'FOR UPDATE',
            [ 'id' => $t_id, 'yookassa' => $payment_service_yookassa, 'outerId' => $outer_id ],
            [ 'numeric_fields' => ['to', 'sum', 'commission', 'total_sum', 'id_transaction_status', 'id_transaction_type'] ]
          );
          if (!$result) return;   // Если объект не найден в БД, то уже не найдётся, возвращаем 200

          $old_status = $result['id_transaction_status'];
          $new_status = $old_status;
          $account_id = $result['to'];
          $amount = floatval($result['sum']);
          $commission = $result['commission'];
          $credited = floatval($result['total_sum']);

          if (!$error && strtoupper($result['currency']) !== strtoupper($decoded['amount']['currency'])) $error = 'Currency mismatch';
          if (!$error && $result['id_transaction_type'] !== $transaction_type_deposit) $error = 'Invalid transaction type';

          $status = !empty($decoded['status']) ? $decoded['status'] : '';
          if ($status === 'pending') $new_status = $transaction_status_pending;
          elseif ($status === 'succeeded') $new_status = $transaction_status_completed;
          elseif ($status === 'canceled') $new_status = $transaction_status_failed;
          elseif (!$error) $error = 'Unknown status';

          if (!$error && $new_status === $transaction_status_completed && $old_status === $transaction_status_pending) {
            if ($amount !== floatval($decoded['amount']['value'])) {
              $amount = floatval($decoded['amount']['value']);
              $credited = round($amount * (1 - $commission / 100), 2);
            }
            $result = $query(
              'UPDATE `currency_account` ' .
              'SET `sum`=`sum`+:amount,`last_edit_user`=NULL,`last_edit_int_timestamp`=UNIX_TIMESTAMP() ' .
              'WHERE `id_currency_account`=:id',
              [ 'id' => $account_id, 'amount' => $credited ]
            );
            if (empty($result['rows'])) $die_with_status(500);
          }

          if ($error) {
            $result = $query(
              'UPDATE `transaction` SET ' .
                '`json`=JSON_MERGE_PRESERVE(`json`,JSON_OBJECT(\'log\',JSON_ARRAY(JSON_OBJECT(' .
                  '\'timestamp\',DATE_FORMAT(UTC_TIMESTAMP(),\'%Y-%m-%dT%H:%i:%sZ\'),' .
                  '\'response\',CAST(:response AS JSON),' .
                  '\'error\',:error' .
                ')))),`last_edit_user`=NULL,`last_edit_int_timestamp`=UNIX_TIMESTAMP() ' .
              'WHERE `id_transaction`=:id',
              [ 'id' => $t_id, 'response' => $response, 'error' => $error ]
            );
          }
          else {
            $result = $query(
              'UPDATE `transaction` SET `sum`=:amount,`total_sum`=:credited,`id_transaction_status`=:status,' .
                '`json`=JSON_MERGE_PRESERVE(`json`,JSON_OBJECT(\'log\',JSON_ARRAY(JSON_OBJECT(' .
                  '\'timestamp\',DATE_FORMAT(UTC_TIMESTAMP(),\'%Y-%m-%dT%H:%i:%sZ\'),' .
                  '\'response\',CAST(:response AS JSON)' .
                ')))),`last_edit_user`=NULL,`last_edit_int_timestamp`=UNIX_TIMESTAMP() ' .
              'WHERE `id_transaction`=:id',
              [ 'id' => $t_id, 'amount' => $amount, 'credited' => $credited, 'response' => $response, 'status' => $new_status ]
            );
          }
          if (empty($result['rows'])) $die_with_status(500);
          $query_commit();

          if ($error) $die_with_status(400);
          return;

        case 'payout':
          $object = $content['object'];
          if (empty($content['object']['id'])) $die_with_status(400);

          $outer_id = $content['object']['id'];

          // Вебхук может вызвать кто угодно. Не доверяем ему, а запрашиваем объект напрямую у юкассы
          $result = $yookassa_call('GET', 'payouts', "/$outer_id");
          $response = $result['raw'];
          $decoded = $result['decoded'];
          if (
            !empty($result['error']) ||
            empty($decoded['id']) || $decoded['id'] !== $outer_id ||
            empty($decoded['status']) ||
            empty($decoded['metadata']['transaction'])
          ) $die_with_status(500);

          $t_id = intval($decoded['metadata']['transaction']);
          if ($decoded['status'] === 'pending') $status = $transaction_status_pending;
          elseif ($decoded['status'] === 'succeeded') $status = $transaction_status_completed;
          elseif ($decoded['status'] === 'canceled') $status = $transaction_status_failed;
          else $die_with_status(400);

          $yookassa_dispatch_payout($t_id, $outer_id, $status, $response, $decoded);
          return;

        default:
          return;
      }
    }
    catch (Exception $e) {
      $die_with_status(500);
    }
  }

  try {
    // Получаем контекст
    $context = $get_context();
    $data = $context['data'];

    /********************************************************************
                             Выполнение действий
    ********************************************************************/

    switch($context['action']) {
    // ===============================================
    //                  Каталог услуг
    // ===============================================

    // Получение категорий и подкатегорий
    case 'getCategories':
      $result = $query(
        'SELECT `id`,IF(`tip`=\'p-cat\',\'category\',\'subcategory\') AS `type`,`id_ref` AS `parent`,' .
          'JSON_VALUE(`pole`,\'$.ru\' RETURNING CHAR(4096)) AS `name` ' .
        'FROM `sprset` ' .
        'WHERE `tip` IN(\'p-cat\',\'p-subcat\') ' .
        'ORDER BY `name`',
        [],
        [ 'numeric_fields' => ['id','parent'] ]
      );
      return $result;

    // Получение списка ID специализаций, продуктов/услуг по списку ID родителя
    case 'getTaxaIdsByParents':
      $parents = isset($data['ids']) && is_array($data['ids']) ?
        array_filter(array_map('intval', $data['ids']), function($id) { return $id > 0; }) :
        [];
      if (!$parents) $die(400, "Parent IDs not set.");
      $level = isset($data['level']) ? $data['level'] : '';
      if ($level !== 'specializations' && $level !== 'products') $die(400, "Level not set.");
      if ($level === 'specializations') {
        $key_name = 'specializations';
        $tip = 'p-spec';
        $ref_tip = 'p-subcat';
      }
      else {
        $key_name = 'products';
        $tip = 'product';
        $ref_tip = 'p-spec';
      }
      $result = $query(
        'SELECT `id`,`id_ref` AS `parent` ' .
        'FROM `sprset` ' .
        'WHERE `tip`=:tip AND `ref_tip`=:refTip AND `id_ref` IN(:parents) ' .
        'ORDER BY JSON_VALUE(`pole`,\'$.ru\')',
        [ 'tip' => $tip, 'refTip' => $ref_tip, 'parents' => $parents ],
        [ 'numeric_fields' => ['id', 'parent'] ]
      );
      $ret = [];
      foreach ($result as $row) {
        if (!isset($ret[$row['parent']])) $ret[$row['parent']] = [ 'id' => $row['parent'], $key_name => [] ];
        $ret[$row['parent']][$key_name][] = $row['id'];
      }
      return array_values($ret);

    // Получение наименований специализаций, продуктов/услуг
    case 'getTaxaByIds':
      $ids = isset($data['ids']) && is_array($data['ids']) ?
        array_filter(array_map('intval', $data['ids']), function($id) { return $id > 0; }) :
        [];
      if (!$ids) $die(400, "IDs not set.");
      $level = isset($data['level']) ? $data['level'] : '';
      if ($level !== 'specializations' && $level !== 'products') $die(400, "Level not set.");
      if ($level === 'specializations') {
        $key_name = 'specializations';
        $tip = 'p-spec';
        $ref_tip = 'p-subcat';
      }
      else {
        $key_name = 'products';
        $tip = 'product';
        $ref_tip = 'p-spec';
      }
      $result = $query(
        'SELECT `id`,`id_ref` AS `parent`,JSON_VALUE(`pole`,\'$.ru\' RETURNING CHAR(4096)) AS `name` ' .
        'FROM `sprset` ' .
        'WHERE `tip`=:tip AND `id` IN(:ids)',
        [ 'tip' => $tip, 'ids' => $ids ],
        [ 'numeric_fields' => ['id', 'parent'] ]
      );
      return $result;

    // ==============================================
    //                  Пользователи
    // ==============================================

    // Получение списка мастеров по городу и услуге
    case 'getContractorsByProduct':
      if ($context['u_role'] === 2) $die(403, 'Wrong user role.');
      // очистка исходных данных
      $city = isset($data['cityId']) ? intval($data['cityId']) : 0;
      if ($city <= 0) $die(400, 'Variable \'cityId\' not set.');
      $product = isset($data['productId']) ? intval($data['productId']) : 0;
      if ($product <= 0) $die(400, 'Variable \'productId\' not set.');
      $is_online = !empty($data['isOnline']);

      $result = $query(
        'SELECT `c`.`id_user` ' .
        'FROM `users` `c` ' .
        ($context['u_id'] ? 'JOIN `users` `u` ON `u`.`id_user`=:user AND `u`.`deleted`=0 ' : '') .
        'WHERE `c`.`id_role`=2 AND `c`.`deleted`=0 AND `c`.`id_city`=:city AND `c`.`active`>0 AND `c`.`id_verification_status`=2 '.
          'AND IF(JSON_VALID(`c`.`json`),' .
            'JSON_LENGTH(JSON_EXTRACT(`c`.`json`,CONCAT(\'$.services."\',:product,\'"\')))>0 ' .
            'AND (:isOnline=0 OR `c`.`json`->\'$.isOnline\'=TRUE),' .
          '0)' .
          ($context['u_id'] ? ' ' .
            'AND IF(JSON_VALID(`u`.`json`) AND JSON_VALID(`c`.`json`),' .
              'JSON_CONTAINS(`u`.`json`,CAST(`c`.`id_user` AS JSON),\'$.blackList\') IS NOT TRUE ' .
              'AND JSON_CONTAINS(`c`.`json`,CAST(`u`.`id_user` AS JSON),\'$.blackList\') IS NOT TRUE,' .
            '0)'
            : ''
          ),
        [ 'user' => $context['u_id'], 'city' => $city, 'product' => $product, 'isOnline' => $is_online ],
        [ 'numeric_fields' => [ 'id_user' ] ]
      );
      return $result;

    // Установить статус верификации водителя без участия администратора
    // Временное решение - верификация должна выполняться администратором
    case 'markUserAsVerified':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      $sql = 'UPDATE `users` SET `id_verification_status`=2 WHERE `id_user`=:user AND (`id_verification_status` IS NULL OR `id_verification_status`=1)';
      return $query($sql, [ 'user' => $context['u_id'] ]);

    // ================================================
    //                  Поездки/заказы
    // ================================================

    // Получить список заказов по заданным параметрам
    case 'getOrderIds':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      $flags = isset($data['flags']) ? intval($data['flags']) : 0;
      if ($flags < 0 || ($flags & 3) === 0 || ($flags & 28) === 0) $die(400, 'Invalid flags.');
      $ostates = [];
      if ($flags & 4) {
        $ostates[] = 1;
        $ostates[] = 6;
      }
      if ($flags & 8) {
        $ostates[] = 2;
        $ostates[] = 5;
      }
      if ($flags & 16) {
        $ostates[] = 3;
        $ostates[] = 4;
      }

      $result = $query(
        'SELECT `o`.`id_order` ' .
        ($context['u_role'] === 2 ?   // Для мастера
          'FROM (' .
              // Заказы, принятые в работу
              'SELECT `o`.`id_order`,`o`.`create_datetime` ' .
              'FROM `order_driver` `d` ' .
              'JOIN `order` `o` ON `o`.`id_order`=`d`.`id_order` ' .
              'WHERE `d`.`not_deleted`=1 AND `d`.`id_user`=:user ' .
                'AND (' .
                  '(`d`.`id_order_driver_status` IN(3,4,5,6) AND `o`.`id_order_status` IN(:ostates))' .
                  (($flags & 16) ? ' OR `d`.`id_order_driver_status`=2' : '') .   // Отменённые для данного мастера
                ') ' .
                'AND `o`.`only_offer`' . (
                  ($flags & 3) === 1 ? '=0' :(
                  ($flags & 3) === 2 ? '>0' :
                  '>=0'
                )) .
            (($flags & 2) === 2 && ($flags & 20) > 0 ?   // Здесь только прямые заказы мастеру, которые ещё не взяты в работу или отменены
              ' UNION ' .
                'SELECT `o`.`id_order`,`o`.`create_datetime` ' .
                'FROM `order_driver_select` `ds` ' .
                'JOIN `order` `o` ON `o`.`id_order`=`ds`.`id_order` ' .
                'WHERE `ds`.`id_user`=:user AND `ds`.`cancel`=0 ' .
                  'AND `o`.`only_offer`>0 ' .
                  'AND `o`.`id_order_status`' . (
                    ($flags & 20) === 4 ? '=6' : (
                    ($flags & 20) === 16 ? '=3' :
                    'IN(3,6)'
                  ))
              : ''
            ) .
            (($flags & 5) === 5 ?   // Здесь только новые заказы с биржи
              ' UNION ' .
                'SELECT `o`.`id_order`,`o`.`create_datetime` ' .
                'FROM `users` `u` ' .
                'JOIN `order` `o` ON `o`.`city_from`=`u`.`id_city` ' .
                'JOIN `users` `c` ON `c`.`id_user`=`o`.`client` AND `c`.`deleted`=0 ' .
                'WHERE `u`.`id_user`=:user ' .
                  'AND `u`.`deleted`=0 '.
                  'AND `o`.`id_order_status`=1 ' .
                  'AND `o`.`only_offer`=0 ' .
                  'AND IF(JSON_VALID(`o`.`options`),' .
                    'JSON_VALUE(`o`.`options`,\'$.product\') REGEXP \'^[0-9]+$\' ' .
                    'AND IF(JSON_VALID(`u`.`json`),' .
                      'JSON_CONTAINS_PATH(`u`.`json`,\'one\',CONCAT(\'$.services."\',JSON_VALUE(`o`.`options`,\'$.product\'),\'"\')) ' .
                      'AND IF(JSON_VALID(`c`.`json`),' .
                        'JSON_CONTAINS(`u`.`json`,CAST(`c`.`id_user` AS JSON),\'$.blackList\') IS NOT TRUE ' .
                        'AND JSON_CONTAINS(`c`.`json`,CAST(`u`.`id_user` AS JSON),\'$.blackList\') IS NOT TRUE,' .
                      '0),' .
                    '0),' .
                  '0)'
              : ''
            ) .
          ') `o` '
        :
          'FROM `order` `o` ' .    // Для клиента
          'WHERE `o`.`client`=:user ' .
            'AND `o`.`id_order_status` IN(:ostates)' .
            'AND `o`.`only_offer`' . (
              ($flags & 3) === 1 ? '=0 ' :(
              ($flags & 3) === 2 ? '>0 ' :
              '>=0 '
            ))
        ) .
        'ORDER BY `o`.`create_datetime` DESC',
        [ 'user' => $context['u_id'], 'ostates' => $ostates ],
        [ 'numeric_fields' => [ 'id_order' ] ]
      );

      return $result;

    // Получить данные заказов по их ID
    case 'getOrdersByIds':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      $order_ids = isset($data['orderIds']) && is_array($data['orderIds']) ?
        array_filter(array_map('intval', $data['orderIds']), function($id) { return $id > 0; }) :
        [];
      if (!$order_ids) $die(400, "Order IDs not set.");
      $sql = 'SELECT ' .
                '`o`.`id_order` AS `id`,' .
                '`o`.`client` AS `client`,' .
                '`c`.`id_user` AS `contractor`,' .
                '`o`.`city_from` AS `city`,' .
                '`o`.`from` AS `address`,' .
                '`o`.`from_lat` AS `latitude`,' .
                '`o`.`from_lng` AS `longitude`,' .
                '`o`.`id_order_status` AS `order_status`,' .
                '`c`.`id_order_driver_status` AS `contractor_status`,' .
                'IF(`o`.`only_offer`>0,1,0) AS `is_direct`,' .
                '`o`.`rating` AS `client_opinion`,' .
                '`c`.`rating` AS `contractor_opinion`,' .
                'DATE_FORMAT(CONVERT_TZ(`o`.`last_edit_datetime`,@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `edited_at`,' .
                'DATE_FORMAT(CONVERT_TZ(`o`.`create_datetime`,@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `created_at`,' .
                'DATE_FORMAT(CONVERT_TZ(NULLIF(`c`.`appoint_datetime`,0),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `appointed_at`,' .
                'DATE_FORMAT(CONVERT_TZ(NULLIF(`c`.`start_datetime`,0),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `started_at`,' .
                'DATE_FORMAT(CONVERT_TZ(NULLIF(`c`.`complete_datetime`,0),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `finished_at`,' .
                'DATE_FORMAT(CONVERT_TZ(NULLIF(`o`.`cancel_datetime`,0),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `canceled_at`,' .
                '`o`.`cancel_reason` AS `cancel_reason`,' .
                'DATE_FORMAT(CONVERT_TZ(NULLIF(`o`.`complete_datetime`,0),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `completed_at`,' .
                'DATE_FORMAT(CONVERT_TZ(NULLIF(`o`.`pending_datetime`,0),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `dispute_at`,' .
                'ROUND(`o`.`sum`,2) AS `desired_price`,' .
                '`c`.`price_estimate` AS `contractor_price`,' .
                '`o`.`price_estimate` AS `agreed_price`,' .
                ($context['u_role'] === 2 ?
                  'IF(`d`.`id_order_driver_status` IN(1,3,4,5,6),JSON_OBJECT(' .
                    '\'id\',`d`.`id_user`,' .
                    '\'price\',IFNULL(`d`.`price_estimate`,0),' .
                    '\'created_at\',DATE_FORMAT(CONVERT_TZ(IF(`d`.`candidacy_datetime`>0,`d`.`candidacy_datetime`,`d`.`appoint_datetime`),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\'),' .
                    '\'comment\',JSON_VALUE(`d`.`options`,\'$.comment\' RETURNING CHAR(65535)),' .
                    '\'ready_in\',`d`.`options`->\'$.readyIn\'' .
                  '),NULL) AS `contractor_offer`,' .
                  'IFNULL(`dc`.`count`,0) AS `offers_count`,' .
                  '`d`.`id_order_driver_status`=2 AS `contractor_canceled`,'
                :
                  '`d`.`drivers` AS `contractor_offers`,'
                ) .
                '`o`.`id_payment_method` AS `payment_way`,' .
                'IF(`ds`.`cancel`=0,`ds`.`id_user`,NULL) AS `invited_contractor`,' .
                'JSON_VALUE(`o`.`options`,\'$.product\') AS `product_id`,' .
                'JSON_VALUE(`p`.`pole`,\'$.ru\' RETURNING CHAR(4096)) AS `product`,' .
                '`o`.`options`->\'$.services\' AS `services`,' .
                'JSON_VALUE(`o`.`options`,\'$.description\' RETURNING CHAR(65535)) AS `description`,' .
                '`o`.`options`->\'$.images\' AS `images`,' .
                'JSON_VALUE(`o`.`options`,\'$.cancelRequestedBy\') AS `cancel_requested_by` ' .
              'FROM `order` `o` ' .
              ($context['u_role'] === 2 ?
                'JOIN LATERAL (SELECT * FROM `users` WHERE `id_user`=`o`.`client` AND `deleted`=0 AND JSON_VALID(`json`)) `uc` '
                :
                ''
              ) .
              'JOIN (SELECT * FROM `users` WHERE `id_user`=:user AND `deleted`=0 AND JSON_VALID(`json`)) `u` ' .
              ($context['u_role'] === 2 ?
                'JOIN LATERAL (' .
                  'SELECT COUNT(1) AS `count` ' .
                  'FROM `order_driver` `d` ' .
                  'JOIN `users` `du` ON `du`.`id_user`=`d`.`id_user` AND `du`.`deleted`=0 ' .
                  'WHERE `d`.`id_order`=`o`.`id_order` AND `d`.`id_order_driver_status` IN(1,3,4,5,6) AND `d`.`not_deleted`=1 ' .
                    'AND JSON_CONTAINS(`uc`.`json`,CAST(`d`.`id_user` AS JSON),\'$.blackList\') IS NOT TRUE ' .
                    'AND IF(JSON_VALID(`du`.`json`),' .
                      'JSON_CONTAINS(`du`.`json`,CAST(`o`.`client` AS JSON),\'$.blackList\') IS NOT TRUE,' .
                    '0)' .
                ') `dc` ' .
                'LEFT JOIN `order_driver` `d` ' .
                  'ON `d`.`id_order`=`o`.`id_order` ' .
                  'AND `d`.`id_order_driver_status` IN(1,2,3,4,5,6) '.
                  'AND `d`.`not_deleted`=1 '.
                  'AND `d`.`id_user`=:user '
              :
                'LEFT JOIN LATERAL (' .
                  'SELECT ' .
                    'JSON_ARRAYAGG(' .
                      'JSON_OBJECT(' .
                        '\'id\',`d`.`id_user`,' .
                        '\'price\',IFNULL(`d`.`price_estimate`,0),' .
                        '\'created_at\',DATE_FORMAT(CONVERT_TZ(IF(`d`.`candidacy_datetime`>0,`d`.`candidacy_datetime`,`d`.`appoint_datetime`),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\'),' .
                        '\'comment\',JSON_VALUE(`d`.`options`,\'$.comment\' RETURNING CHAR(65535)),' .
                        '\'ready_in\',`d`.`options`->\'$.readyIn\'' .
                      ')' .
                    ') AS `drivers` ' .
                  'FROM `order_driver` `d` ' .
                  'JOIN `users` `du` ON `du`.`id_user`=`d`.`id_user` AND `du`.`deleted`=0 ' .
                  'WHERE `d`.`id_order`=`o`.`id_order` AND `d`.`id_order_driver_status` IN(1,3,4,5,6) AND `d`.`not_deleted`=1 ' .
                    'AND JSON_CONTAINS(`u`.`json`,CAST(`d`.`id_user` AS JSON),\'$.blackList\') IS NOT TRUE ' .
                    'AND IF(JSON_VALID(`du`.`json`),' .
                      'JSON_CONTAINS(`du`.`json`,CAST(:user AS JSON),\'$.blackList\') IS NOT TRUE,' .
                    '0)' .
                ') `d` ON TRUE '
              ) .
              ($context['u_role'] === 2 ?
                'LEFT JOIN `order_driver_select` `ds` ' .
                  'ON `o`.`only_offer`>0 AND `ds`.`id_order`=`o`.`id_order` AND `ds`.`id_user`=:user AND `ds`.`cancel`=0 '
              :
                'LEFT JOIN LATERAL (' .
                  'SELECT `ds`.`id_user`,0 AS `cancel` ' .
                  'FROM `order_driver_select` `ds` ' .
                  'WHERE `ds`.`id_order`=`o`.`id_order` AND `ds`.`cancel`=0 ' .
                  'ORDER BY `ds`.`create_datetime` DESC ' .
                  'LIMIT 1' .
                ') `ds` ON `o`.`only_offer`>0 '
              ) .
              'LEFT JOIN `order_driver` `c` ' .
                'ON `o`.`id_order_status` IN(2,3,4,5) ' .
                'AND `c`.`id_order`=`o`.`id_order` ' .
                'AND `c`.`not_deleted`=1 ' .
                'AND `c`.`id_order_driver_status` IN(3,4,5,6) ' .
              'LEFT JOIN `sprset` `p` ' .
                'ON `p`.`tip`=\'product\' ' .
                'AND `p`.`id`=JSON_VALUE(`o`.`options`,\'$.product\') ' .
              'WHERE `o`.`id_order` IN(:orderIds) ' .
                ($context['u_role'] === 2 ?
                  'AND (' .
                    '(' .
                      '`o`.`id_order_status`=1 ' .
                      'AND `u`.`id_city`=`o`.`city_from` ' .
                      'AND IF (JSON_VALID(`o`.`options`),' .
                        'JSON_VALUE(`o`.`options`,\'$.product\') REGEXP \'^[0-9]+$\' ' .
                        'AND JSON_CONTAINS_PATH(`u`.`json`,\'one\',CONCAT(\'$.services."\',JSON_VALUE(`o`.`options`,\'$.product\'),\'"\')) ' .
                        'AND JSON_CONTAINS(`u`.`json`,CAST(`uc`.`id_user` AS JSON),\'$.blackList\') IS NOT TRUE ' .
                        'AND JSON_CONTAINS(`uc`.`json`,CAST(`u`.`id_user` AS JSON),\'$.blackList\') IS NOT TRUE,' .
                      '0)' .
                    ')' .
                    'OR `ds`.`id_order` IS NOT NULL ' .
                    'OR `d`.`id_order` IS NOT NULL' .
                  ')'
                :
                  'AND `o`.`client`=:user'
                );
      $options = [
        'json_fields' => ['contractor_offers', 'contractor_offer', 'services', 'images'],
        'numeric_fields' => [
          'id', 'client', 'contractor', 'city', 'latitude', 'longitude', 'order_status', 'contractor_status',
          'is_direct', 'client_opinion', 'contractor_opinion', 'desired_price', 'contractor_price', 'agreed_price',
          'offers_count', 'contractor_canceled', 'payment_way', 'invited_contractor', 'product_id', 'cancel_requested_by'
        ]
      ];
      $result = $query($sql, ['orderIds' => $order_ids, 'user' => $context['u_id']], $options);
      if (isset($result['services'])) $result['services'] = (object)$result['services'];
      return $result;

    // Создать новый заказ
    case 'createOrder':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      if ($context['u_role'] !== 1) $die(403, 'Wrong user role.');
      // очистка исходных данных
      $var_names = [ 'cityId', 'address', 'productId', 'description', 'price', 'paymentFlow' ];
      if (isset($data['contractorId'])) {
        $var_names[] = 'services';
      }
      foreach ($var_names as $name) {
        if (!isset($data[$name])) $die(400, "Variable '$name' not set.");
      }
      $payment_flow = trim(strval($data['paymentFlow']));
      if ($payment_flow === 'direct') $payment_method = $payment_method_cash;
      elseif ($payment_flow === 'platform') $payment_method = $payment_method_card;
      else $die(400, 'Invalid payment flow value.');
      $city_id = intval($data['cityId']);
      $address = trim(strval($data['address']));
      $product_id = intval($data['productId']);
      $description = trim(strval($data['description']));
      $price = round(floatval($data['price']), 2);

      if ($payment_method === $payment_method_card) {
        $result = $query_one(
          'SELECT `sum`,`id_currency_account_status` AS `status` FROM `currency_account` ' .
          'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1',
          [ 'user' => $context['u_id'], 'currency' => $currency ],
          [ 'numeric_fields' => ['sum', 'status'] ]
        );
        if (!$result) $die(400, 'Account not found.');
        if ($result['status'] !== $account_status_active) $die(400, 'Wrong account status.');
        if ($result['sum'] < $price) $die(400, 'Insufficient funds.');
      }

      if (isset($data['contractorId'])) {
        $is_direct = true;
        $contractor_id = intval($data['contractorId']);
        if ($contractor_id <= 0) $die(400, 'Bad contractor ID.');
        if (empty($data['services']) || !is_array($data['services'])) $die(400, 'Bad services data.');
        $result = $query_one(
          'SELECT `co`.`json`->\'$.services\' `services`,' .
            'JSON_CONTAINS(`co`.`json`,CAST(`cl`.`id_user` AS JSON),\'$.blackList\') `bl_client`,' .
            'JSON_CONTAINS(`cl`.`json`,CAST(`co`.`id_user` AS JSON),\'$.blackList\') `bl_contractor` ' .
          'FROM `users` `cl` JOIN `users` `co` ' .
          'WHERE `cl`.`id_user`=:user AND `cl`.`deleted`=0 AND JSON_VALID(`cl`.`json`) '.
            'AND `co`.`id_user`=:contractor AND `co`.`deleted`=0 AND JSON_VALID(`co`.`json`) ' .
            'AND `co`.`id_city`=:city ',
          [ 'user' => $context['u_id'], 'contractor' => $contractor_id, 'city' => $city_id ],
          [ 'json_fields' => ['services'], 'numeric_fields' => ['bl_client', 'bl_contractor'] ]
        );
        if ($result === null) $die(400, 'User not found.');
        if ($result['bl_client']) $die(400, 'User is blacklisted.');
        if ($result['bl_contractor']) $die(400, 'Contractor is blacklisted.');
        $products = $result['services'];
        if (!$products || !is_array($products)) $die(400, 'Bad contractor.');
        if (!isset($products[$product_id])) $die(400, 'Contractor does not provide this service.');
        $contractor_services = $products[$product_id];
        $service_names = [];
        $actual_price = 0.0;
        foreach ($data['services'] as $service) {
          $srv_name = trim(strval($service));
          if (!$srv_name || !empty($service_names[$srv_name])) $die(400, 'Bad services data.');
          foreach ($contractor_services as $service_data) {
            if (!empty($service_data['service']) && $service_data['service'] === $srv_name) {
              $service_names[$srv_name] = true;
              $srv_price = isset($service_data['price']) ? floatval($service_data['price']) : 0.0;
              $actual_price = round($actual_price + $srv_price, 2);
              continue 2;
            }
          }
          $die(400, 'Contractor does not provide this service.');
        }
        if ($price !== $actual_price) $die(400, 'Price changed.');
      }
      else {
        $is_direct = false;
      }
      if (!$address || $product_id <= 0 || $price <= 0) $die(400, 'Wrong data.');
      $order_data = [
        'client' => $context['u_id'],
        'city' => $city_id,
        'address' => $address,
        'productId' => $product_id,
        'description' => $description,
        'price' => $price,
        'pMethod' => $payment_method
      ];

      // добавление изображений
      if (!empty($context['files']['attachments'])) {
        $order_data['images'] = [];
        $attachments = $context['files']['attachments'];
        if (count($attachments) > 10) $attachments = array_slice($attachments, 0, 10);
        foreach ($attachments as $index => $file) {
          $ext = substr(pathinfo($file['name'],PATHINFO_EXTENSION),0,63);
          $filename_upload = $base64url_encode(join('', array_map(function() { return chr(rand(0, 255)); }, range(0, 8)))) . ($ext ? ".$ext" : '');

          // Записать данные файла в таблицу
          // Сначала записываем атомарно, без транзакции. Позже бесхозные файлы можно будет удалить.
          $upload_data = [
            'name' => $file['name'],
            'name_upload' => $filename_upload,
            'type' => $file['type'],
            'size' => $file['size']
          ];
          $result = $query(
            'INSERT INTO `dropbox_link`(`json`) VALUES(' .
              'JSON_OBJECT(' .
                '\'name\',:name,' .
                '\'name_upload\',:name_upload,' .
                '\'type\',:type,' .
                '\'size\',:size,' .
                '\'created\',NOW(0)' .
              ')' .
            ')',
            $upload_data
          );
          if (empty($result['id'])) $die(500, 'Database insert error.');
          $upload_id = $result['id'];

          // загрузить файл на dropbox
          $response = upload_to_dropbox(file_get_contents($file['tmp_name']), $filename_upload, $upload_id);
          if (!empty($response['error'])) $die(500, $response['error']);
          $order_data['images'][] = $upload_id;
          $attachments[$index]['id'] = $sql_escape($upload_id);
          $attachments[$index]['dropbox_response'] = $sql_escape(json_encode($response['data'], JSON_UNESCAPED_UNICODE + JSON_UNESCAPED_SLASHES));
        }
      }
      else {
        $attachments = [];
      }

      // Только когда все файлы успешно загружены, открываем транзакцию
      $query_transaction();

      $result = $query_one(
        'SELECT `name`,`family`,`middle` FROM `users` WHERE `id_user`=:user AND `deleted`=0 FOR SHARE',
        [ 'user' => $context['u_id'] ]
      );
      if ($result === null) $die(400, 'User not found.');
      $username = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));

      if ($payment_method === $payment_method_card) {
        // Повторная проверка после начала транзакции - теоретически что-нибудь могло измениться
        $result = $query_one(
          'SELECT `id_currency_account` AS `id`,`sum`,`id_currency_account_status` AS `status` FROM `currency_account` ' .
          'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
          [ 'user' => $context['u_id'], 'currency' => $currency ],
          [ 'numeric_fields' => ['id', 'sum', 'status'] ]
        );
        if (!$result) $die(400, 'Account not found.');
        if ($result['status'] !== $account_status_active) $die(400, 'Wrong account status.');
        if ($result['sum'] < $price) $die(400, 'Insufficient funds.');
        $account_id = $result['id'];
      }
      else {
        $account_id = null;
      }

      if ($is_direct) {
        $result = $query_one(
          'SELECT `co`.`name`,`co`.`family`,`co`.`middle`,`co`.`json`->\'$.services\' `services`,' .
            'JSON_CONTAINS(`co`.`json`,CAST(`cl`.`id_user` AS JSON),\'$.blackList\') `bl_client`,' .
            'JSON_CONTAINS(`cl`.`json`,CAST(`co`.`id_user` AS JSON),\'$.blackList\') `bl_contractor` ' .
          'FROM `users` `cl` JOIN `users` `co` ' .
          'WHERE `cl`.`id_user`=:user AND `cl`.`deleted`=0 AND JSON_VALID(`cl`.`json`) ' .
            'AND `co`.`id_user`=:contractor AND `co`.`deleted`=0 AND JSON_VALID(`co`.`json`) ' .
            'AND `co`.`id_city`=:city ' .
          'FOR SHARE',
          [ 'user' => $context['u_id'], 'contractor' => $contractor_id, 'city' => $city_id ],
          [ 'json_fields' => ['services'], 'numeric_fields' => ['bl_client', 'bl_contractor'] ]
        );
        if ($result === null) $die(400, 'User not found.');
        if ($result['bl_client']) $die(400, 'User is blacklisted.');
        if ($result['bl_contractor']) $die(400, 'Contractor is blacklisted.');
        $products = $result['services'];
        if (!$products || !is_array($products)) $die(400, 'Bad contractor.');
        $username_contractor = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));
        if (!isset($products[$product_id])) $die(400, 'Contractor does not provide this service.');
        $contractor_services = $products[$product_id];
        $services = [];
        $actual_price = 0.0;
        foreach (array_keys($service_names) as $srv_name) {
          $srv_name = strval($srv_name);
          foreach ($contractor_services as $service_data) {
            if (!empty($service_data['service']) && $service_data['service'] === $srv_name) {
              $srv_price = isset($service_data['price']) ? floatval($service_data['price']) : 0.0;
              $services[] = [
                'service' => $srv_name,
                'price' => $srv_price
              ];
              $actual_price = round($actual_price + $srv_price, 2);
              continue 2;
            }
          }
          $die(400, 'Contractor does not provide this service.');
        }
        if ($price !== $actual_price) $die(400, 'Price changed.');
        $order_data['services'] = $services;
      }

      $result = $query('SELECT 1 FROM `city` WHERE `id_city`=:city FOR SHARE', [ 'city' => $city_id ]);
      if (!$result) $die(400, 'City not found.');

      $ret = $query(
        'INSERT INTO `order`('.
          '`client`,`from`,`to`,`datetime_start_plan`,`comment`,`flight_number`,`terminal`,`passenger_count`,`luggage_count`,' .
          '`placard`,`id_payment_method`,`id_order_status`,`max_rating`,`last_edit_datetime`,`create_datetime`,`create_user`,' .
          '`confirm_limit_datetime`,`confirm_datetime`,`sum`,`pay_datetime`,`approve_datetime`,`cancel_datetime`,' .
          '`complete_datetime`,`estimated_waiting_datetime`,`max_waiting_datetime`,`code`,`process_datetime`,' .
          '`pending_datetime`,`log`,`options`,`contact`,`create_ip`,`offer_datetime`,`only_offer`,`city_from`' .
        ') VALUES(' .
          ':client,' .  // client
          ':address,' .   // from
          '\'\',0,\'\',\'\',\'\',1,0,\'\',' .   // to, datetime_start_plan, comment, flight_number, terminal, passenger_count, luggage_count, placard
          ':pMethod,' .   // id_payment_method
          ($is_direct ? '6,' : '1,') .   // id_order_status
          '5,0,' .   // max_rating, last_edit_datetime
          'NOW(0),:client,' .   // create_datetime, create_user
          '0,0,:price,0,0,0,' .   // confirm_limit_datetime, confirm_datetime, sum, pay_datetime, approve_datetime, cancel_datetime
          '0,0,' .   // complete_datetime, estimated_waiting_datetime
          'NOW(0)+INTERVAL 14 DAY,' .   //  max_waiting_datetime
          '\'\',' .   // code
          ($is_direct ? '0,' : 'NOW(0),') .   // process_datetime
          '0,\'\',' . // pending_datetime, log
          'JSON_OBJECT(' .   // options
            '\'product\',:productId,' .
            '\'description\',:description' .
            ($is_direct ? ',\'services\',CAST(:services AS JSON)' : '') .
            ($attachments ? ',\'images\',JSON_ARRAY(:images)' : '') .
          '),' .
          '\'\',0,' .   // contact, create_ip
          ($is_direct ? 'NOW(0),' : '0,') .   // offer_datetime
          ($is_direct ? '1,' : '0,') .   // only_offer
          ':city' .    // city_from
        ')',
        $order_data
      );
      if (empty($ret['id'])) $die(500, 'Database insert error.');
      $order_id = $ret['id'];

      if ($attachments) {
        $updates = [];
        $inserts = [];
        $oid = $sql_escape($order_id);
        $uid = $sql_escape($context['u_id']);
        foreach ($attachments as $file) {
          $updates[] = "ROW($file[id],$oid,$file[dropbox_response])";
          $inserts[] = "($uid,$file[id])";
        }
        if ($updates) {
          $result = $query(
            'UPDATE `dropbox_link` ' .
            'JOIN (VALUES ' . join(',', $updates) . ') `data`(`file`,`order`,`response`) ' .
            'SET `private`=0,`json`=JSON_SET(' .
              '`json`,' .
              '\'$.response\',CAST(`response` AS JSON),' .
              '\'$.orderId\',`order`' .
            ') WHERE `file`=`id_dropbox_link`',
            []
          );
          if (!isset($result['rows']) || $result['rows'] !== count($updates)) $die(500, 'Database error.');
        }

        if ($inserts) {
          $result = $query('INSERT INTO `users_dropbox_link`(`id_user`,`id_dropbox_link`) VALUES' . join(',', $inserts),
            []
          );
          if (!isset($result['rows']) || $result['rows'] !== count($inserts)) $die(500, 'Database insert error.');
        }
      }

      if ($payment_method === $payment_method_card) {
        $result = $query(
          'INSERT INTO `transaction`' .
          '(`from`,`sum`,`currency`,`commission`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,`create_user`,`create_int_timestamp`) ' .
          'VALUES(:from,:amount,:currency,0,:amount,:json,:status,:type,:user,UNIX_TIMESTAMP())',
          [
            'from' => $account_id, 'amount' => $price, 'currency' => $currency,
            'json' => ['order' => $order_id],
            'status' => $transaction_status_completed, 'type' => $transaction_type_reserve, 'user' => $context['u_id']
          ]
        );
        if (empty($result['id'])) $die(500, 'Database insert error.');
        $result = $query(
          'UPDATE `currency_account` SET `sum`=`sum`-:amount,`reserved`=`reserved`+:amount ' .
          'WHERE `id_currency_account`=:id',
          [ 'id' => $account_id, 'amount' => $price ]
        );
        if (empty($result['rows'])) $die(500, 'Database error.');
      }

      if ($is_direct) {
        $result = $query(
          'INSERT INTO `order_driver_select`' .
          '(`id_order`,`id_user`,`create_datetime`,`order_edit_datetime`,`order_select_type`,`cancel_datetime`) ' .
          'VALUES(:order,:user,NOW(0),0,\'Processing\',0)',
          [ 'order' => $order_id, 'user' => $contractor_id ]
        );
        // В таблице order_driver_select нет AUTO_INCREMENT ключа
        if (empty($result['rows'])) $die(500, 'Database insert error.');

        // Создаём системное сообщение для мастера
        $result = $query(
          'INSERT INTO `message`' .
          '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
          '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
          'VALUES(4,2,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype)',
          [
            'order' => $order_id,
            'user' => $context['u_id'],
            'contractor' => $contractor_id,
            'rtype' => $chat_recipient_type,
            'mtype' => $message_system,
            'value' => [ 'text' => "Пользователь $username предложил заказ пользователю $username_contractor.", 'eventType' => 'DIRECT_ORDER' ]
          ]
        );
        if (empty($result['id'])) $die(500, 'Database insert error.');
      }

      $query_commit();

      return $ret;

    // Изменить заказ
    case 'updateOrder':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      if ($context['u_role'] !== 1) $die(403, 'Wrong user role.');
      // очистка исходных данных
      $order_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($order_id <= 0) $die(400, 'Order ID not set.');
      $result = $query_one(
        'SELECT ROUND(`sum`,2) `sum`,`id_payment_method`,`only_offer` FROM `order` ' .
        'WHERE `id_order`=:order AND `client`=:client AND `id_order_status` IN(1,6)',
        [ 'order' => $order_id, 'client' => $context['u_id'] ],
        [ 'numeric_fields' => ['sum', 'id_payment_method', 'only_offer'] ]
      );
      if (!$result) $die(400, 'Order not found.');
      $old_price = floatval($result['sum']);
      $payment_method = $result['id_payment_method'];
      $is_direct = $result['only_offer'] > 0;

      $address = isset($data['address']) ? trim(strval($data['address'])) : '';
      $description = isset($data['description']) ? trim(strval($data['description'])) : null;
      $price = isset($data['price']) ? round(floatval($data['price']), 2) : 0.0;

      if ($payment_method === $payment_method_card && $price !== $old_price && !$is_direct) {
        $result = $query_one(
          'SELECT `sum`,`id_currency_account_status` AS `status` FROM `currency_account` ' .
          'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1',
          [ 'user' => $context['u_id'], 'currency' => $currency ],
          [ 'numeric_fields' => ['sum', 'status'] ]
        );
        if (!$result) $die(400, 'Account not found.');
        if ($result['status'] !== $account_status_active) $die(400, 'Wrong account status.');
        if ($result['sum'] < round($price - $old_price, 2)) $die(400, 'Insufficient funds.');
      }

      // добавление изображений
      $attachments = [];
      if ((isset($data['attachments']) && is_array($data['attachments'])) || !empty($context['files']['attachments'])) {
        $has_attachments = true;
        $old_attachments = isset($data['attachments']) && is_array($data['attachments']) ? $data['attachments'] : [];
        $dupes = [];
        foreach ($old_attachments as $index => $file_id) {
          if (!is_int($index) || $index < 0 || $index > 9 || !is_int($file_id) || in_array($file_id, $dupes, true)) {
            $die(400, 'Invalid attachments data.');
          }
          $dupes[] = $file_id;
        }

        if (!empty($context['files']['attachments'])) {
          $attachments = $context['files']['attachments'];
          if (count($attachments) + count($old_attachments) > 10) $die(400, 'Too many attachments.');
          foreach ($attachments as $index => $file) {
            $ext = substr(pathinfo($file['name'],PATHINFO_EXTENSION),0,63);
            $filename_upload = $base64url_encode(join('', array_map(function() { return chr(rand(0, 255)); }, range(0, 8)))) . ($ext ? ".$ext" : '');

            // Записать данные файла в таблицу
            // Сначала записываем атомарно, без транзакции. Позже бесхозные файлы можно будет удалить.
            $upload_data = [
              'name' => $file['name'],
              'name_upload' => $filename_upload,
              'type' => $file['type'],
              'size' => $file['size']
            ];
            $result = $query(
              'INSERT INTO `dropbox_link`(`json`) VALUES(' .
                'JSON_OBJECT(' .
                  '\'name\',:name,' .
                  '\'name_upload\',:name_upload,' .
                  '\'type\',:type,' .
                  '\'size\',:size,' .
                  '\'created\',NOW(0)' .
                ')' .
              ')',
              $upload_data
            );
            if (empty($result['id'])) $die(500, 'Database insert error.');
            $upload_id = $result['id'];

            // загрузить файл на dropbox
            $response = upload_to_dropbox(file_get_contents($file['tmp_name']), $filename_upload, $upload_id);
            if (!empty($response['error'])) $die(500, $response['error']);
            $attachments[$index]['id'] = $sql_escape($upload_id);
            $attachments[$index]['dropbox_response'] = $sql_escape(json_encode($response['data'], JSON_UNESCAPED_UNICODE + JSON_UNESCAPED_SLASHES));
          }
        }
      }
      else {
        $has_attachments = false;
      }

      // Только когда все файлы успешно загружены, открываем транзакцию
      $query_transaction();
      $result = $query_one(
        'SELECT `name`,`family`,`middle` FROM `users` WHERE `id_user`=:user AND `deleted`=0 FOR SHARE',
        [ 'user' => $context['u_id'] ]
      );
      if ($result === null) $die(400, 'User not found.');
      $username = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));

      $result = $query_one(
        'SELECT `from`,ROUND(`sum`,2) `sum`,`id_payment_method`,' .
          'JSON_VALUE(`options`,\'$.description\' RETURNING CHAR(65535)) `description`,' .
          '`options`->\'$.images\' `attachments`,`only_offer` ' .
        'FROM `order` WHERE `id_order`=:order AND `client`=:client AND `id_order_status` IN(1,6) FOR UPDATE',
        [ 'order' => $order_id, 'client' => $context['u_id'] ],
        [ 'json_fields' => ['attachments'], 'numeric_fields' => ['sum', 'id_payment_method', 'only_offer'] ]
      );
      if ($result === null) $die(400, 'Order not found.');
      $order_data = $result;
      $saved_attachments = isset($order_data['attachments']) && is_array($order_data['attachments']) ? $order_data['attachments'] : [];

      if (
        $order_data['id_payment_method'] === $payment_method_card &&
        $price > 0 &&
        $price !== floatval($order_data['sum']) &&
        $order_data['only_offer'] === 0
      ) {
        // Повторная проверка после начала транзакции - теоретически что-нибудь могло измениться
        $result = $query_one(
          'SELECT `id_currency_account` AS `id`,`sum`,`id_currency_account_status` AS `status` FROM `currency_account` ' .
          'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
          [ 'user' => $context['u_id'], 'currency' => $currency ],
          [ 'numeric_fields' => ['id', 'sum', 'status'] ]
        );
        if (!$result) $die(400, 'Account not found.');
        if ($result['status'] !== $account_status_active) $die(400, 'Wrong account status.');
        if ($result['sum'] < round($price - $order_data['sum'], 2)) $die(400, 'Insufficient funds.');
        $account_id = $result['id'];
      }
      else {
        $account_id = null;
      }

      if ($has_attachments) {
        if ($old_attachments) {
          $result = $query_one(
            'SELECT COUNT(*) `c` FROM `dropbox_link` `l` ' .
            'JOIN `users_dropbox_link` `u` ON `u`.`id_dropbox_link`=`l`.`id_dropbox_link` ' .
            'WHERE `l`.`id_dropbox_link` IN(:files) AND `l`.`deleted`=0 AND JSON_VALUE(`l`.`json`,\'$.orderId\')=:order ' .
              'AND `u`.`id_user`=:user AND `u`.`owner`=1 ' .
            'FOR SHARE',
            [ 'files' => array_values($old_attachments),'user' => $context['u_id'], 'order' => $order_id ],
            [ 'numeric_fields' => ['c'] ]
          );
          if ($result !== count($old_attachments)) $die(500, 'Bad attachments data.');
        }
        $deleted_attachments = array_values(array_diff($saved_attachments, $old_attachments));
        if ($deleted_attachments) {
          // Не удаляем файлы из Dropbox - это сделает сборщик мусора
          $result = $query(
            'UPDATE `dropbox_link` `l` ' .
            'JOIN `users_dropbox_link` `u` ON `u`.`id_dropbox_link`=`l`.`id_dropbox_link` ' .
            'SET `l`.`json`=JSON_REMOVE(`l`.`json`,\'$.orderId\'),`private`=1 ' .
            'WHERE `l`.`id_dropbox_link` IN(:files) AND `l`.`deleted`=0 AND JSON_VALUE(`l`.`json`,\'$.orderId\')=:order ' .
              'AND `u`.`id_user`=:user AND `u`.`owner`=1 ',
            [ 'files' => $deleted_attachments,'user' => $context['u_id'], 'order' => $order_id ]
          );
          if ($result['rows'] !== count($deleted_attachments)) $die(500, 'Database error.');
        }
        if ($attachments) {
          $updates = [];
          $inserts = [];
          $oid = $sql_escape($order_id);
          $uid = $sql_escape($context['u_id']);
          foreach ($attachments as $file) {
            $updates[] = "ROW($file[id],$oid,$file[dropbox_response])";
            $inserts[] = "($uid,$file[id])";
          }

          if ($updates) {
            $result = $query(
              'UPDATE `dropbox_link` ' .
              'JOIN (VALUES ' . join(',', $updates) . ') `data`(`file`,`order`,`response`) ' .
              'SET `private`=0,`json`=JSON_SET(' .
                '`json`,' .
                '\'$.response\',CAST(`response` AS JSON),' .
                '\'$.orderId\',`order`' .
              ') WHERE `file`=`id_dropbox_link`',
              []
            );
            if (!isset($result['rows']) || $result['rows'] !== count($updates)) $die(500, 'Database error.');
          }

          if ($inserts) {
            $result = $query('INSERT INTO `users_dropbox_link`(`id_user`,`id_dropbox_link`) VALUES' . join(',', $inserts),
              []
            );
            if (!isset($result['rows']) || $result['rows'] !== count($inserts)) $die(500, 'Database insert error.');
          }
        }

        $new_attachments = [];
        for ($i = 0; $i <= 9; $i++) {
          if (isset($old_attachments[$i])) $new_attachments[] = $old_attachments[$i];
          elseif ($attachments) $new_attachments[] = array_shift($attachments)['id'];
        }
      }

      $updates = [];
      if ($address && $address !== $order_data['from']) $updates[] = '`from`=:address';
      if ($price > 0 && $price !== floatval($order_data['sum']) && $order_data['only_offer'] === 0) {
        $updates[] = '`sum`=:price';
        if ($order_data['id_payment_method'] === $payment_method_card) {
          if ($price > $order_data['sum']) {
            $result = $query(
              'INSERT INTO `transaction`' .
              '(`from`,`sum`,`currency`,`commission`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
                '`create_user`,`create_int_timestamp`) ' .
              'VALUES(:from,:amount,:currency,0,:amount,:json,:status,:type,:user,UNIX_TIMESTAMP())',
              [
                'from' => $account_id, 'amount' => round($price - $order_data['sum'], 2), 'currency' => $currency,
                'json' => ['order' => $order_id],
                'status' => $transaction_status_completed, 'type' => $transaction_type_reserve, 'user' => $context['u_id']
              ]
            );
            if (empty($result['id'])) $die(500, 'Database insert error.');
            $result = $query(
              'UPDATE `currency_account` SET `sum`=`sum`-:amount,`reserved`=`reserved`+:amount ' .
              'WHERE `id_currency_account`=:id',
              [ 'id' => $account_id, 'amount' => round($price - $order_data['sum'], 2) ]
            );
            if (empty($result['rows'])) $die(500, 'Database error.');
          }
          else {
            $result = $query(
              'INSERT INTO `transaction`' .
              '(`to`,`sum`,`currency`,`commission`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
                '`create_user`,`create_int_timestamp`) ' .
              'VALUES(:to,:amount,:currency,0,:amount,:json,:status,:type,:user,UNIX_TIMESTAMP())',
              [
                'to' => $account_id, 'amount' => round($order_data['sum'] - $price, 2), 'currency' => $currency,
                'json' => ['order' => $order_id],
                'status' => $transaction_status_completed, 'type' => $transaction_type_unreserve, 'user' => $context['u_id']
              ]
            );
            if (empty($result['id'])) $die(500, 'Database insert error.');
            $result = $query(
              'UPDATE `currency_account` SET `sum`=`sum`+:amount,`reserved`=`reserved`-:amount ' .
              'WHERE `id_currency_account`=:id',
              [ 'id' => $account_id, 'amount' => round($order_data['sum'] - $price, 2) ]
            );
            if (empty($result['rows'])) $die(500, 'Database error.');
          }
        }
      }
      if (
        (isset($description) && $description !== $order_data['description']) ||
        ($has_attachments && $new_attachments !== $order_data['attachments'])
      ) {
        $updates[] = '`options`=JSON_SET(`options`' .
          (isset($description) && $description !== $order_data['description'] ? ',\'$.description\',:description' : '') .
          ($has_attachments && $new_attachments !== $order_data['attachments'] ? ',\'$.images\',JSON_ARRAY(:attachments)' : '') .
        ')';
      }
      if ($updates) {
        $updates[] = '`last_edit_datetime`=NOW(0)';
        $updates[] = '`last_edit_user`=:client';
        $ret = $query(
          'UPDATE `order` SET ' . join(',', $updates) . ' WHERE `id_order`=:order',
          [
            'order' => $order_id, 'client' => $context['u_id'], 'address' => $address,
            'price' => $price, 'description' => $description, 'attachments' => isset($new_attachments) ? $new_attachments : []
          ]
        );
        if (empty($ret['rows'])) $die(500, 'Database error.');

        if ($order_data['only_offer'] === 0) {
          $result = $query(
            'SELECT `id_user` FROM `order_driver` ' .
            'WHERE `id_order`=:order AND `id_order_driver_status`=1 AND `not_deleted`=1 FOR SHARE',
            [ 'order' => $order_id ],
            [ 'numeric_fields' => ['id_user'] ]
          );
          $active_drivers = $result ?: [];
        }
        else {
          $result = $query_one(
            'SELECT `id_user` FROM `order_driver_select` WHERE `id_order`=:order AND `cancel`=0 ' .
            'ORDER BY `create_datetime` DESC LIMIT 1 FOR SHARE',
            [ 'order' => $order_id ],
            [ 'numeric_fields' => ['id_user'] ]
          );
          $active_drivers = $result ? [ $result ] : [];
        }
        if ($active_drivers) {
          $inserts = [];
          $oid = $sql_escape($order_id);
          $user = $sql_escape($context['u_id']);
          $rtype = $chat_recipient_type;
          $mtype = $message_system;
          foreach ($active_drivers as $driver) {
            $uid = $sql_escape($driver);
            $value = $sql_escape(json_encode([
              'text' => "Пользователь $username изменил условия заказа.",
              'eventType' => 'ORDER_UPDATE'
            ], JSON_UNESCAPED_UNICODE + JSON_UNESCAPED_SLASHES));
            $inserts[] = "(4,2,CONCAT($oid,':',$uid),$rtype,'',$value,0,NOW(0),$user,$mtype)";
          }
          $result = $query(
            'INSERT INTO `message`(' .
              '`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
              '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`' .
            ') VALUES' . join(',', $inserts),
            []
          );
          if (!isset($result['rows']) || $result['rows'] !== count($inserts)) $die(500, 'Database insert error.');
        }
      }
      else {
        $ret = [ 'rows' => 0 ];
      }

      $query_commit();
      return $ret;

    // Клиент отменяет заказ
    case 'cancelOrderByClient':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      if ($context['u_role'] !== 1) $die(403, 'Wrong user role.');
      // очистка исходных данных
      $order_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($order_id <= 0) $die(400, 'Order ID not set.');
      if (!isset($data['reason'])) $die(400, "Variable 'reason' not set.");
      $reason = trim(strval($data['reason']));

      $query_transaction();
      $result = $query_one(
        'SELECT `name`,`family`,`middle` FROM `users` WHERE `id_user`=:user AND `deleted`=0 FOR SHARE',
        [ 'user' => $context['u_id'] ]
      );
      if ($result === null) $die(400, 'User not found.');
      $username = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));

      $result = $query_one(
        'SELECT `o`.`id_payment_method`,`o`.`id_order_status`,ROUND(`o`.`sum`,2) `sum`,' .
          'JSON_VALUE(`o`.`options`,\'$.cancelRequestedBy\') `cancel_requested_by`,`o`.`price_estimate`,' .
          '`o`.`only_offer`>0 `is_offer`,ROUND(`d`.`sum`,2) `fee`,`d`.`id_order_driver_status`,' .
          'IFNULL(`d`.`id_user`,`ds`.`id_user`) AS `contractor` ' .
        'FROM `order` `o` ' .
        'LEFT JOIN `order_driver` `d` '.
          'ON `d`.`id_order`=`o`.`id_order` ' .
          'AND `d`.`id_order_driver_status` IN(3,4,5,6) ' .
          'AND `d`.`not_deleted`=1 ' .
        'LEFT JOIN `order_driver_select` `ds` ' .
          'ON `o`.`only_offer`> 0 '.
          'AND `ds`.`id_order`=`o`.`id_order` ' .
        'WHERE `o`.`id_order`=:order AND `o`.`client`=:client ' .
        'FOR UPDATE OF `o`,`d` FOR SHARE OF `ds`',
        [ 'order' => $order_id, 'client' => $context['u_id'] ],
        [ 'numeric_fields' => [
            'id_payment_method', 'id_order_status', 'sum', 'cancel_requested_by',
            'price_estimate', 'is_offer', 'fee', 'id_order_driver_status', 'contractor'
          ]
        ]
      );
      if ($result === null) $die(400, 'Order not found.');
      $payment_method = $result['id_payment_method'];
      $ostate = $result['id_order_status'];
      $dstate = $result['id_order_driver_status'];
      $contractor = $result['contractor'];
      if (
        ($ostate !== 1 && $ostate !== 6 && $ostate !== 2) ||
        ($ostate === 2 && (
          $dstate === 6 ||
          (($dstate === 4 || $dstate === 5) && $cancel_requested_by !== $contractor))
        )
      ) {
        $die(400, 'Invalid order state.');
      }
      $price = floatval($ostate === 2 ? $result['price_estimate'] : $result['sum']);
      $commission = $result['fee'];
      $cancel_requested_by = $result['cancel_requested_by'];
      $is_offer = !!$result['is_offer'];

      // Для исполнителя заказ отменяется в любом случае
      if ($payment_method === $payment_method_cash && $contractor && $commission > 0) {
        $account_id = $query_one(
          'SELECT `id_currency_account` AS `id` FROM `currency_account` ' .
          'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
          [ 'user' => $contractor, 'currency' => $currency ],
          [ 'numeric_fields' => ['id'] ]
        );
        if (!$account_id) $die(400, 'Account not found.');
        $result = $query(
          'INSERT INTO `transaction`' .
          '(`to`,`sum`,`currency`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
            '`create_user`,`create_int_timestamp`) ' .
          'VALUES(:to,0,:currency,:amount,:json,:status,:type,:user,UNIX_TIMESTAMP())',
          [
            'to' => $account_id, 'amount' => $commission, 'currency' => $currency,
            'json' => ['order' => $order_id],
            'status' => $transaction_status_completed, 'type' => $transaction_type_refund, 'user' => $context['u_id']
          ]
        );
        if (empty($result['id'])) $die(500, 'Database insert error.');
        $result = $query(
          'UPDATE `currency_account` SET `sum`=`sum`+:amount,`reserved`=`reserved`-:amount ' .
          'WHERE `id_currency_account`=:id',
          [ 'id' => $account_id, 'amount' => $commission ]
        );
        if (empty($result['rows'])) $die(500, 'Database error.');
      }

      // Если запрос с биржи и отменён по запросу исполнителя, то он возвращается на биржу.
      // Иначе отменяется полностью.
      if (!$is_offer && $cancel_requested_by && $cancel_requested_by === $contractor) {
        $result = $query(
          'UPDATE `order_driver` SET `id_order_driver_status`=2,`cancel_reason`=:reason,`cancel_datetime`=NOW(0) ' .
          'WHERE `id_order`=:order AND `id_user`=:contractor',
          [ 'order' => $order_id, 'contractor' => $contractor, 'reason' => $reason ]
        );
        if (empty($result['rows'])) $die(500, 'Database error.');

        $ret = $query(
          'UPDATE `order` SET `id_order_status`=1,`approve_datetime`=0,' .
            '`options`=JSON_REMOVE(`options`,\'$.cancelRequestedBy\'),' .
            '`last_edit_datetime`=NOW(0),`last_edit_user`=:client ' .
          'WHERE `id_order`=:order',
          [ 'order' => $order_id, 'client' => $context['u_id'] ]
        );
        if (empty($ret['rows'])) $die(500, 'Database error.');
      }
      else {
        $ret = $query(
          'UPDATE `order` SET `id_order_status`=3,`cancel_reason`=:reason,`cancel_datetime`=NOW(0),' .
            '`options`=JSON_REMOVE(`options`,\'$.cancelRequestedBy\'),' .
            '`last_edit_datetime`=NOW(0),`last_edit_user`=:client ' .
          'WHERE `id_order`=:order',
          [ 'order' => $order_id, 'client' => $context['u_id'], 'reason' => $reason ]
        );
        if (empty($ret['rows'])) $die(500, 'Database error.');

        if ($payment_method === $payment_method_card) {
          $account_id = $query_one(
            'SELECT `id_currency_account` AS `id` FROM `currency_account` ' .
            'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
            [ 'user' => $context['u_id'], 'currency' => $currency ],
            [ 'numeric_fields' => ['id'] ]
          );
          if (!$account_id) $die(400, 'Account not found.');
          $result = $query(
            'INSERT INTO `transaction`' .
            '(`to`,`sum`,`currency`,`commission`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
              '`create_user`,`create_int_timestamp`) ' .
            'VALUES(:to,:amount,:currency,0,:amount,:json,:status,:type,:user,UNIX_TIMESTAMP())',
            [
              'to' => $account_id, 'amount' => $price, 'currency' => $currency,
              'json' => ['order' => $order_id],
              'status' => $transaction_status_completed, 'type' => $transaction_type_unreserve, 'user' => $context['u_id']
            ]
          );
          if (empty($result['id'])) $die(500, 'Database insert error.');
          $result = $query(
            'UPDATE `currency_account` SET `sum`=`sum`+:amount,`reserved`=`reserved`-:amount ' .
            'WHERE `id_currency_account`=:id',
            [ 'id' => $account_id, 'amount' => $price ]
          );
          if (empty($result['rows'])) $die(500, 'Database error.');
        }

        // Отменяем оставшихся исполнителей, если есть
        $active_drivers = $query(
          'SELECT `id_user` FROM `order_driver` ' .
          'WHERE `id_order`=:order ' .
            ($contractor ? 'AND `id_user`<>:contractor ' : '') .
            'AND `id_order_driver_status`<>2 AND `not_deleted`=1 ' .
          'FOR UPDATE',
          [ 'order' => $order_id, 'contractor' => $contractor ],
          [ 'numeric_fields' => ['id_user'] ]
        );
        if ($active_drivers) {
          if ($payment_method === $payment_method_cash) {
            $result = $query(
              'UPDATE (' .
                'SELECT MIN(`a1`.`id_currency_account`) AS `id_currency_account` ' .
                'FROM `currency_account` `a1` ' .
                'WHERE `a1`.`id_user` IN(:contractors) AND `a1`.`currency`=:currency ' .
                'GROUP BY `a1`.`id_user`' .
              ') `ref` ' .
              'JOIN `currency_account` `a` ON `a`.`id_currency_account`=`ref`.`id_currency_account` ' .
              'JOIN `order_driver` `d` ON `d`.`id_user`=`a`.`id_user` AND `d`.`id_order`=:order ' .
              'SET `a`.`sum`=`a`.`sum`+ROUND(`d`.`sum`,2),`a`.`reserved`=`a`.`reserved`-ROUND(`d`.`sum`,2) ' .
              'WHERE ROUND(`d`.`sum`,2)>0',
              [ 'order' => $order_id, 'contractors' => $active_drivers, 'currency' => $currency ]
            );
            if (!isset($result['rows'])) $die(500, 'Database error.');  // Здесь rows может быть 0

            $result = $query(
              'INSERT INTO `transaction`' .
              '(`to`,`sum`,`currency`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
                '`create_user`,`create_int_timestamp`) ' .
              'SELECT MIN(`a`.`id_currency_account`),0,:currency,ROUND(ANY_VALUE(`d`.`sum`),2),:json,:status,:type,:user,UNIX_TIMESTAMP() ' .
              'FROM `currency_account` `a` ' .
              'JOIN `order_driver` `d` ON `d`.`id_user`=`a`.`id_user` AND `d`.`id_order`=:order ' .
              'WHERE `a`.`id_user` IN(:contractors) AND `a`.`currency`=:currency AND ROUND(`d`.`sum`,2)>0 ' .
              'GROUP BY `a`.`id_user`',
              [
                'order' => $order_id, 'contractors' => $active_drivers, 'currency' => $currency, 'json' => ['order' => $order_id],
                'status' => $transaction_status_completed, 'type' => $transaction_type_refund, 'user' => $context['u_id']
              ]
            );
            if (!isset($result['rows'])) $die(500, 'Database error.');  // Здесь rows может быть 0
          }

          $result = $query(
            'INSERT INTO `message`' .
            '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
              '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
            'SELECT 4,2,CONCAT(:order,\':\',`c`.`id`),:rtype,\'\',:value,0,NOW(0),:user,:mtype ' .
            'FROM JSON_TABLE(' .
              'JSON_ARRAY(:contractors),\'$[*]\' ' .
              'COLUMNS(`id` INT PATH \'$\')' .
            ') AS `c`',
            [
              'order' => $order_id,
              'user' => $context['u_id'],
              'contractors' => $active_drivers,
              'rtype' => $chat_recipient_type,
              'mtype' => $message_system,
              'value' => [
                'text' => "Пользователь $username отменил заказ.",
                'eventType' => 'ORDER_CANCEL'
              ]
            ]
          );
          if (empty($result['rows']) || $result['rows'] !== count($active_drivers)) $die(500, 'Database insert error.');
        }
      }

      if ($contractor) {
        $result = $query(
          'INSERT INTO `message`' .
          '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
          '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
          'VALUES(4,2,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype)',
          [
            'order' => $order_id,
            'user' => $context['u_id'],
            'contractor' => $contractor,
            'rtype' => $chat_recipient_type,
            'mtype' => $message_system,
            'value' => [
              'text' => $cancel_requested_by === $contractor ?
                "Пользователь $username согласился отменить заказ." :
                "Пользователь $username отменил заказ.",
              'eventType' => 'ORDER_CANCEL'
            ]
          ]
        );
        if (empty($result['id'])) $die(500, 'Database insert error.');
      }

      $query_commit();
      return $ret;

    // Мастер отменяет заказ
    case 'cancelOrderByContractor':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      if ($context['u_role'] !== 2) $die(403, 'Wrong user role.');
      // очистка исходных данных
      $order_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($order_id <= 0) $die(400, 'Order ID not set.');
      if (!isset($data['reason'])) $die(400, "Variable 'reason' not set.");
      $reason = trim(strval($data['reason']));

      $query_transaction();
      $result = $query_one(
        'SELECT `name`,`family`,`middle` FROM `users` WHERE `id_user`=:user AND `deleted`=0 FOR SHARE',
        [ 'user' => $context['u_id'] ]
      );
      if ($result === null) $die(400, 'User not found.');
      $username = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));

      $result = $query_one(
        'SELECT `o`.`client`,`o`.`id_payment_method`,`o`.`id_order_status`,ROUND(`o`.`sum`,2) `sum`,' .
          'JSON_VALUE(`o`.`options`,\'$.cancelRequestedBy\')=`o`.`client` `cancel_requested`,' .
          '`o`.`price_estimate`,ROUND(`d`.`sum`,2) `fee`,`d`.`id_order_driver_status`,`s`.`id_order` IS NOT NULL `is_offer` ' .
        'FROM `order` `o` ' .
        'LEFT JOIN `order_driver` `d` ON `d`.`id_order`=`o`.`id_order` AND `d`.`id_user`=:contractor AND `not_deleted`=1 ' .
        'LEFT JOIN `order_driver_select` `s` ON `only_offer`>0 AND `s`.`id_order`=`o`.`id_order` AND `s`.`id_user`=:contractor AND `cancel`=0 ' .
        'WHERE `o`.`id_order`=:order ' .
        'FOR UPDATE OF `o`,`d` FOR SHARE OF `s`',
        [ 'order' => $order_id, 'contractor' => $context['u_id'] ],
        [ 'numeric_fields' => [
            'client', 'id_payment_method', 'id_order_status', 'sum', 'cancel_requested',
            'price_estimate', 'fee', 'id_order_driver_status', 'is_offer'
          ]
        ]
      );
      if ($result === null) $die(400, 'Order not found.');
      $client = $result['client'];
      $ostate = $result['id_order_status'];
      $dstate = $result['id_order_driver_status'];
      $is_offer = $result['is_offer'] > 0;
      $cancel_requested = !!$result['cancel_requested'];
      if ($dstate === null && !$is_offer) $die(400, 'Order not found.');
      $in_proper_state =
        (($ostate === 1 || $ostate == 6) && ($dstate === null || $dstate === 1)) ||   // в ожидании исполнителя
        ($ostate === 2 && (
          $dstate === 1 || $dstate === 3 ||  // принят в работу, но работа ещё не начата
          ($cancel_requested && ($dstate === 4 || $dstate === 5 || $dstate === 6))  // в работе, но клиент запросил отмену
        ));
      if (!$in_proper_state) {
        $die(400, 'Invalid order state.');
      }
      $payment_method = $result['id_payment_method'];
      $commission = $result['fee'];
      $price = floatval($ostate === 2 ? $result['price_estimate'] : $result['sum']);

      if ($payment_method === $payment_method_cash && $commission > 0) {
        $account_id = $query_one(
          'SELECT `id_currency_account` AS `id` FROM `currency_account` ' .
          'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
          [ 'user' => $context['u_id'], 'currency' => $currency ],
          [ 'numeric_fields' => ['id'] ]
        );
        if (!$account_id) $die(400, 'Account not found.');
        $result = $query(
          'INSERT INTO `transaction`' .
          '(`to`,`sum`,`currency`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
            '`create_user`,`create_int_timestamp`) ' .
          'VALUES(:to,0,:currency,:amount,:json,:status,:type,:user,UNIX_TIMESTAMP())',
          [
            'to' => $account_id, 'amount' => $commission, 'currency' => $currency,
            'json' => ['order' => $order_id],
            'status' => $transaction_status_completed, 'type' => $transaction_type_refund, 'user' => $context['u_id']
          ]
        );
        if (empty($result['id'])) $die(500, 'Database insert error.');
        $result = $query(
          'UPDATE `currency_account` SET `sum`=`sum`+:amount,`reserved`=`reserved`-:amount ' .
          'WHERE `id_currency_account`=:id',
          [ 'id' => $account_id, 'amount' => $commission ]
        );
        if (empty($result['rows'])) $die(500, 'Database error.');
      }

      if ($is_offer) {
        // Полная отмена заказа
        $ret = $query(
          'UPDATE `order` SET `id_order_status`=3,`cancel_reason`=:reason,`cancel_datetime`=NOW(0),' .
            '`options`=JSON_REMOVE(`options`,\'$.cancelRequestedBy\'),' .
            '`last_edit_datetime`=NOW(0),`last_edit_user`=:contractor ' .
          'WHERE `id_order`=:order',
          [ 'order' => $order_id, 'contractor' => $context['u_id'], 'reason' => $reason ]
        );
        if (empty($ret['rows'])) $die(500, 'Database error.');

        if ($payment_method === $payment_method_card) {
          $account_id = $query_one(
            'SELECT `id_currency_account` AS `id` FROM `currency_account` ' .
            'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
            [ 'user' => $client, 'currency' => $currency ],
            [ 'numeric_fields' => ['id'] ]
          );
          if (!$account_id) $die(400, 'Account not found.');
          $result = $query(
            'INSERT INTO `transaction`' .
            '(`to`,`sum`,`currency`,`commission`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
              '`create_user`,`create_int_timestamp`) ' .
            'VALUES(:to,:amount,:currency,0,:amount,:json,:status,:type,:user,UNIX_TIMESTAMP())',
            [
              'to' => $account_id, 'amount' => $price, 'currency' => $currency,
              'json' => ['order' => $order_id],
              'status' => $transaction_status_completed, 'type' => $transaction_type_unreserve, 'user' => $context['u_id']
            ]
          );
          if (empty($result['id'])) $die(500, 'Database insert error.');
          $result = $query(
            'UPDATE `currency_account` SET `sum`=`sum`+:amount,`reserved`=`reserved`-:amount ' .
            'WHERE `id_currency_account`=:id',
            [ 'id' => $account_id, 'amount' => $price ]
          );
          if (empty($result['rows'])) $die(500, 'Database error.');
        }
      }
      else {
        // Только отзыв предложения
        $result = $query(
          'UPDATE `order_driver` SET `id_order_driver_status`=2,`cancel_reason`=:reason,`cancel_datetime`=NOW(0) ' .
          'WHERE `id_order`=:order AND `id_user`=:contractor',
          [ 'order' => $order_id, 'contractor' => $context['u_id'], 'reason' => $reason ]
        );
        if (empty($result['rows'])) $die(500, 'Database error.');

        $ret = $query(
          'UPDATE `order` SET ' .
            ($dstate !== 1 ? '`id_order_status`=1,`approve_datetime`=0,`options`=JSON_REMOVE(`options`,\'$.cancelRequestedBy\'),' : '') .
            '`last_edit_datetime`=NOW(0),`last_edit_user`=:contractor ' .
          'WHERE `id_order`=:order',
          [ 'order' => $order_id, 'contractor' => $context['u_id'] ]
        );
        if (empty($ret['rows'])) $die(500, 'Database error.');
      }

      $result = $query(
        'INSERT INTO `message`' .
        '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
        '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
        'VALUES(4,2,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype)',
        [
          'order' => $order_id,
          'user' => $context['u_id'],
          'contractor' => $context['u_id'],
          'rtype' => $chat_recipient_type,
          'mtype' => $message_system,
          'value' => [
            'text' => $is_offer || $dstate === 3 ?
              "Пользователь $username отказался выполнять заказ." :
              ($cancel_requested ?
                "Пользователь $username согласился отменить заказ." :
                "Пользователь $username отозвал своё предложение."),
            'eventType' => !$is_offer && $dstate !== 3 && !$cancel_requested ?
              'OFFER_REVOKE' :
              'ORDER_CANCEL'
          ]
        ]
      );
      if (empty($result['id'])) $die(500, 'Database insert error.');

      $query_commit();
      return $ret;

    // Запросить отмену заказа, который уже в работе
    case 'requestCancelOrder':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      // очистка исходных данных
      $order_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($order_id <= 0) $die(400, 'Order ID not set.');

      $query_transaction();
      $result = $query_one(
        'SELECT `name`,`family`,`middle` FROM `users` WHERE `id_user`=:user AND `deleted`=0 FOR SHARE',
        [ 'user' => $context['u_id'] ]
      );
      if ($result === null) $die(400, 'User not found.');
      $username = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));

      $result = $query_one(
        'SELECT `id_order_status`,`d`.`id_user` `contractor`,`id_order_driver_status`,' .
          'JSON_CONTAINS_PATH(`o`.`options`,\'one\',\'$.cancelRequestedBy\') AS `cancel_requested` ' .
        'FROM `order` `o` ' .
        'LEFT JOIN `order_driver` `d` ON `d`.`id_order`=`o`.`id_order` AND `d`.`id_order_driver_status` IN(4,5,6) AND `not_deleted`=1 ' .
        'WHERE `o`.`id_order`=:order ' .
          'AND ' . ($context['u_role'] === 2 ? '`d`.`id_user`' : '`client`') . '=:user ' .
        'FOR UPDATE OF `o` FOR SHARE OF `d`',
        [ 'order' => $order_id, 'user' => $context['u_id'] ],
        [ 'numeric_fields' => ['id_order_status', 'contractor', 'id_order_driver_status', 'cancel_requested'] ]
      );
      if ($result === null) $die(400, 'Order not found.');
      $ostate = $result['id_order_status'];
      $dstate = $result['id_order_driver_status'];
      $in_proper_state =
        $result['cancel_requested'] === 0 &&   // Отмена заказа ещё не запрошена
        $ostate === 2 && (   // Заказ принят в работу
          $dstate === 4 || $dstate === 5 ||   // Заказ в работе
          ($dstate === 6 && $context['u_role'] === 1)   // Работа завершена исполнителем, клиент запрашивает отмену
        );
      if (!$in_proper_state) {
        $die(400, 'Invalid order state.');
      }
      $contractor = $result['contractor'];

      $ret = $query(
        'UPDATE `order` SET `options`=JSON_SET(`options`,\'$.cancelRequestedBy\',:user),' .
          '`last_edit_datetime`=NOW(0),`last_edit_user`=:user ' .
        'WHERE `id_order`=:order',
        [ 'order' => $order_id, 'user' => $context['u_id'] ]
      );
      if (empty($ret['rows'])) $die(500, 'Database error.');

      $result = $query(
        'INSERT INTO `message`' .
        '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
        '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
        'VALUES(4,2,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype)',
        [
          'order' => $order_id,
          'user' => $context['u_id'],
          'contractor' => $contractor,
          'rtype' => $chat_recipient_type,
          'mtype' => $message_system,
          'value' => [ 'text' => "Пользователь $username предлагает отменить заказ.", 'eventType' => 'REQUEST_CANCEL' ]
        ]
      );
      if (empty($result['id'])) $die(500, 'Database insert error.');

      $query_commit();
      return $ret;

    // Отозвать запрос на отмену заказа
    case 'revokeOrderCancellation':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      // очистка исходных данных
      $order_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($order_id <= 0) $die(400, 'Order ID not set.');

      $query_transaction();
      $result = $query_one(
        'SELECT `name`,`family`,`middle` FROM `users` WHERE `id_user`=:user AND `deleted`=0 FOR SHARE',
        [ 'user' => $context['u_id'] ]
      );
      if ($result === null) $die(400, 'User not found.');
      $username = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));

      $result = $query_one(
        'SELECT `d`.`id_user` `contractor`,JSON_VALUE(`o`.`options`,\'$.cancelRequestedBy\')=:user `cancel_requested` FROM `order` `o` ' .
        'JOIN `order_driver` `d` ON `d`.`id_order`=`o`.`id_order` AND `d`.`id_order_driver_status` IN(4,5,6) AND `not_deleted`=1 ' .
        'WHERE `o`.`id_order`=:order ' .
        'FOR UPDATE OF `o` FOR SHARE OF `d`',
        [ 'order' => $order_id, 'user' => $context['u_id'] ],
        [ 'numeric_fields' => ['contractor', 'cancel_requested'] ]
      );
      if ($result === null) $die(400, 'Order not found.');
      if ($result['cancel_requested'] === 0) $die(400, 'Invalid order state.');
      $contractor = $result['contractor'];

      $ret = $query(
        'UPDATE `order` SET `options`=JSON_REMOVE(`options`,\'$.cancelRequestedBy\'),' .
          '`last_edit_datetime`=NOW(0),`last_edit_user`=:user ' .
        'WHERE `id_order`=:order',
        [ 'order' => $order_id, 'user' => $context['u_id'] ]
      );
      if (empty($ret['rows'])) $die(500, 'Database error.');

      $result = $query(
        'INSERT INTO `message`' .
        '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
        '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
        'VALUES(4,2,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype)',
        [
          'order' => $order_id,
          'user' => $context['u_id'],
          'contractor' => $contractor,
          'rtype' => $chat_recipient_type,
          'mtype' => $message_system,
          'value' => [ 'text' => "Пользователь $username отозвал предложение отменить заказ.", 'eventType' => 'REVOKE_CANCEL_REQUEST' ]
        ]
      );
      if (empty($result['id'])) $die(500, 'Database insert error.');

      $query_commit();
      return $ret;

    case 'openOrderDispute':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      // очистка исходных данных
      $order_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($order_id <= 0) $die(400, 'Order ID not set.');
      $claim = isset($data['claim']) ? trim(strval($data['claim'])) : '';
      if (!$claim) $die(400, "Variable 'claim' empty.");

      $query_transaction();
      $result = $query_one(
        'SELECT `name`,`family`,`middle` FROM `users` WHERE `id_user`=:user AND `deleted`=0 FOR SHARE',
        [ 'user' => $context['u_id'] ]
      );
      if ($result === null) $die(400, 'User not found.');
      $username = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));

      $result = $query_one(
        'SELECT `id_order_status`,`id_order_driver_status`,`d`.`id_user` `contractor` ' .
        'FROM `order` `o` ' .
        'JOIN `order_driver` `d` ON `d`.`id_order`=`o`.`id_order` AND `d`.`id_order_driver_status` IN(3,4,5,6) AND `not_deleted`=1 ' .
        'WHERE `o`.`id_order`=:order ' .
          'AND ' . ($context['u_role'] === 2 ? '`d`.`id_user`' : '`o`.`client`') . '=:user ' .
        'FOR UPDATE OF `o` FOR SHARE OF `d`',
        [ 'order' => $order_id, 'user' => $context['u_id'] ],
        [ 'numeric_fields' => ['id_order_status', 'id_order_driver_status', 'contractor'] ]
      );
      if ($result === null) $die(400, 'Order not found.');
      $ostate = $result['id_order_status'];
      $dstate = $result['id_order_driver_status'];
      if ($ostate !== 2 || ($dstate !== 4 && $dstate !== 5 && $dstate !== 6))  $die(400, 'Invalid order state.');
      $contractor = $result['contractor'];

      $ret = $query(
        'UPDATE `order` SET `id_order_status`=5,' .
          '`options`=JSON_REMOVE(`options`,\'$.cancelRequestedBy\'),' .
          '`last_edit_datetime`=NOW(0),`last_edit_user`=:user ' .
        'WHERE `id_order`=:order',
        [ 'order' => $order_id, 'user' => $context['u_id'] ]
      );
      if (empty($ret['rows'])) $die(500, 'Database error.');

      $result = $query(
        'INSERT INTO `message`' .
        '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
        '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
        'VALUES(:user,1,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype)',
        [
          'order' => $order_id,
          'user' => $context['u_id'],
          'contractor' => $contractor,
          'rtype' => $chat_recipient_type,
          'mtype' => $message_dispute,
          'value' => $claim
        ]
      );
      if (empty($result['id'])) $die(500, 'Database insert error.');
      $msg_id = $result['id'];

      $result = $query(
        'INSERT INTO `message`' .
        '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
        '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`,`id_message_upper`) ' .
        'VALUES(4,2,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype,:related)',
        [
          'order' => $order_id,
          'user' => $context['u_id'],
          'contractor' => $contractor,
          'rtype' => $chat_recipient_type,
          'mtype' => $message_system,
          'related' => $msg_id,
          'value' => [ 'text' => "Пользователь $username открыл спор по заказу.", 'eventType' => 'ORDER_DISPUTE' ]
        ]
      );
      if (empty($result['id'])) $die(500, 'Database insert error.');

      $query_commit();
      return $ret;

    // Принять прямой заказ от клиента
    case 'acceptDirectOrder':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      if ($context['u_role'] !== 2) $die(403, 'Wrong user role.');
      // очистка исходных данных
      $order_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($order_id <= 0) $die(400, 'Order ID not set.');

      // Блокировка нужна, чтобы не создать две машины сразу
      $result = $query_one(
        'SELECT GET_LOCK(:lock,5) `lock`',
        [ 'lock' => "{$car_lock_name}_{$context['u_id']}" ],
        [ 'numeric_fields' => ['lock'] ]
      );
      if (!$result) $die(500, 'Database lock error.');

      $query_transaction();
      $result = $query_one(
        'SELECT `co`.`id_user` `contractor`,`cl`.`id_user` `client`,' .
          '`co`.`name`,`co`.`family`,`co`.`middle`,`o`.`id_payment_method`,ROUND(`o`.`sum`,2) `sum`,' .
          'IF(`co`.`id_user` AND `cl`.`id_user`,JSON_CONTAINS(`co`.`json`,CAST(`cl`.`id_user` AS JSON),\'$.blackList\'),0) `bl_client`,' .
          'IF(`co`.`id_user` AND `cl`.`id_user`,JSON_CONTAINS(`cl`.`json`,CAST(`co`.`id_user` AS JSON),\'$.blackList\'),0) `bl_contractor` ' .
        'FROM `order` `o` ' .
        'JOIN `order_driver_select` `s` ON `s`.`id_order`=`o`.`id_order` ' .
        'LEFT JOIN `users` `co` ON `co`.`id_user`=:contractor AND `co`.`deleted`=0  AND JSON_VALID(`co`.`json`) ' .
        'LEFT JOIN `users` `cl` ON `cl`.`id_user`=`o`.`client` AND `cl`.`deleted`=0  AND JSON_VALID(`cl`.`json`) ' .
        'WHERE `o`.`id_order`=:order AND `only_offer`>0 AND `id_order_status`=6 AND `s`.`id_user`=:contractor AND `cancel`=0 ' .
        'FOR UPDATE OF `o` FOR SHARE OF `s`,`co`,`cl`',
        [ 'order' => $order_id, 'contractor' => $context['u_id'] ],
        [ 'numeric_fields' => ['contractor', 'client', 'id_payment_method', 'sum', 'bl_client', 'bl_contractor'] ]
      );
      if ($result === null) $die(400, 'Order not found.');
      if (!$result['contractor'] || !$result['client']) $die(400, 'User not found.');
      if ($result['bl_client']) $die(400, 'Client is blacklisted.');
      if ($result['bl_contractor']) $die(400, 'User is blacklisted.');
      $username = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));
      $payment_method = $result['id_payment_method'];
      $price = floatval($result['sum']);

      if ($payment_method === $payment_method_cash) {
        $commission = !empty(taxi::$data['site_constants']['commission_deal']['value']) ? taxi::$data['site_constants']['commission_deal']['value'] : 0;
        $commission_amount = round($price * $commission / 100, 2);
        if ($commission_amount > 0) {
          $result = $query_one(
            'SELECT `id_currency_account` AS `id`,`sum`,`id_currency_account_status` AS `status` FROM `currency_account` ' .
            'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
            [ 'user' => $context['u_id'], 'currency' => $currency ],
            [ 'numeric_fields' => ['id', 'sum', 'status'] ]
          );
          if (!$result) $die(400, 'Account not found.');
          if ($result['status'] !== $account_status_active) $die(400, 'Wrong account status.');
          if ($result['sum'] < $commission_amount) $die(400, 'Insufficient funds.');
          $account_id = $result['id'];

          $result = $query(
            'INSERT INTO `transaction`' .
            '(`from`,`sum`,`currency`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
              '`create_user`,`create_int_timestamp`) ' .
            'VALUES(:from,:amount,:currency,0,:json,:status,:type,:user,UNIX_TIMESTAMP())',
            [
              'from' => $account_id, 'amount' => $commission_amount, 'currency' => $currency,
              'json' => ['order' => $order_id],
              'status' => $transaction_status_completed, 'type' => $transaction_type_commission, 'user' => $context['u_id']
            ]
          );
          if (empty($result['id'])) $die(500, 'Database insert error.');
          $result = $query(
            'UPDATE `currency_account` SET `sum`=`sum`-:amount,`reserved`=`reserved`+:amount ' .
            'WHERE `id_currency_account`=:id',
            [ 'id' => $account_id, 'amount' => $commission_amount ]
          );
          if (empty($result['rows'])) $die(500, 'Database error.');
        }
      }
      else {
        $commission_amount = null;
      }

      // Получим ID машины или создадим новую
      $car_id = $query_one(
        'SELECT `car`.`id_car` FROM `car_users` JOIN `car` ON `car_users`.`id_car`=`car`.`id_car` ' .
        'WHERE `car_users`.`id_user`=:contractor LIMIT 1 FOR SHARE',
        [ 'contractor' => $context['u_id'] ],
        [ 'numeric_fields' => ['id_car'] ]
      );
      if (!$car_id) {
        do {
          // Существует гипотетический риск коллизии в `license_plate`, хотя практически он около нуля
          try {
            $result = $query(
              'INSERT INTO `car`(`seats`,`license_plate`,`photo_link`,`json`) ' .
              'VALUES(4,LPAD(CONV(ROUND(RAND()*4503599627370496),10,36),10,\'$\'),\'\',\'{}\')',
              []
            );
            $car_id = isset($result['id']) ? $result['id'] : 0;
          }
          catch (Exception $e) {
            if ($e->getCode() !== 1062) {  // ER_DUP_ENTRY
              throw $e;
            }
          }
        } while (!$car_id);
        $result = $query(
          'INSERT INTO `car_users` VALUES(:car,:contractor,1)',
          [ 'car' => $car_id, 'contractor' => $context['u_id'] ]
        );
        // В таблице car_users нет AUTO_INCREMENT ключа
        if (empty($result['rows'])) $die(500, 'Database insert error.');
      }
      try {
        // Даже если здесь будет сбой, при закрытии соединения блокировка всё равно снимется.
        $query('DO RELEASE_LOCK(:lock)', [ 'lock' => "{$car_lock_name}_{$context['u_id']}" ]);
      }
      catch (Exception $e) {}

      $result = $query(
        'INSERT INTO `order_driver`(' .
          '`id_order`,`id_user`,`id_car`,`id_payment_method`,`sum`,`pay_datetime`,`index`,`max_rating`,`candidacy_datetime`,`appoint_datetime`,' .
          '`cancel_datetime`,`arrive_datetime`,`start_datetime`,`complete_datetime`,`id_order_driver_status`,`price_estimate`,`options`' .
        ') VALUES(' .
          ':order,:contractor,:car,:pMethod,:commission,0,' .  // id_order, id_user, id_car, id_payment_method, sum, pay_datetime
          'IFNULL((SELECT `index`+1 FROM `order_driver` `d` WHERE `id_order`=:order ORDER BY `index` DESC LIMIT 1 FOR UPDATE),1),' .  // index
          '5,0,NOW(0),0,0,' .  // max_rating, candidacy_datetime, appoint_datetime, cancel_datetime, arrive_datetime
          '0,0,3,:price,\'{}\'' .  // start_datetime, complete_datetime, id_order_driver_status, price_estimate, options
        ')',
        [
          'order' => $order_id, 'contractor' => $context['u_id'], 'car' => $car_id,
          'pMethod' => $payment_method, 'commission' => $commission_amount, 'price' => $price
        ]
      );
      // В таблице order_driver нет AUTO_INCREMENT ключа
      if (empty($result['rows'])) $die(500, 'Database insert error.');

      $result = $query(
        'INSERT INTO `message`' .
        '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
        '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
        'VALUES(4,2,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype)',
        [
          'order' => $order_id,
          'user' => $context['u_id'],
          'contractor' => $context['u_id'],
          'rtype' => $chat_recipient_type,
          'mtype' => $message_system,
          'value' => [ 'text' => "Пользователь $username принял заказ.", 'eventType' => 'ORDER_APPOINT' ]
        ]
      );
      if (empty($result['id'])) $die(500, 'Database insert error.');

      $ret = $query(
        'UPDATE `order` SET `price_estimate`=:price,`id_order_status`=2,`last_edit_datetime`=NOW(0),' .
          '`last_edit_user`=:contractor,`approve_datetime`=NOW(0) ' .
        'WHERE `id_order`=:order',
        [ 'order' => $order_id, 'contractor' => $context['u_id'], 'price' => $price ]
      );
      if (empty($ret['rows'])) $die(500, 'Database error.');

      $query_commit();

      return $ret;

    // Создать предложение мастера
    case 'createOffer':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      if ($context['u_role'] !== 2) $die(403, 'Wrong user role.');
      // очистка исходных данных
      $order_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($order_id <= 0) $die(400, 'Order ID not set.');
      $price = isset($data['price']) ? round(floatval($data['price']), 2) : 0;
      $comment = isset($data['comment']) ? trim(strval($data['comment'])) : '';
      $ready_in =
        isset($data['readyInTime']) && isset($data['readyInUnit']) ?
        [ 'value' => intval($data['readyInTime']), 'unit' => trim(strval($data['readyInUnit'])) ] :
        null;
      if (!isset($data['comment'])) $var = 'comment';
      elseif ($price <= 0) $var = 'price';
      elseif (!isset($data['readyInTime'])) $var = 'readyInTime';
      elseif (!isset($data['readyInUnit'])) $var = 'readyInUnit';
      else $var = false;
      if ($var) $die(400, "Variable '$var' not set.");

      // Блокировка нужна, чтобы не создать две машины сразу
      $result = $query_one(
        'SELECT GET_LOCK(:lock,5) `lock`',
        [ 'lock' => "{$car_lock_name}_{$context['u_id']}" ],
        [ 'numeric_fields' => ['lock'] ]
      );
      if (!$result) $die(500, 'Database lock error.');

      $query_transaction();
      $result = $query_one(
        'SELECT `co`.`id_user` `contractor`,`cl`.`id_user` `client`,`co`.`name`,`co`.`family`,`co`.`middle`,' .
          '`o`.`id_order` `order`,`o`.`id_payment_method`,`d`.`id_order_driver_status`,`d`.`not_deleted`,' .
          'IF(`co`.`id_user` AND `cl`.`id_user`,JSON_CONTAINS(`co`.`json`,CAST(`cl`.`id_user` AS JSON),\'$.blackList\'),0) `bl_client`,' .
          'IF(`co`.`id_user` AND `cl`.`id_user`,JSON_CONTAINS(`cl`.`json`,CAST(`co`.`id_user` AS JSON),\'$.blackList\'),0) `bl_contractor` ' .
        'FROM `users` `co` ' .
        'LEFT JOIN `order` `o` ON `o`.`id_order`=:order AND `only_offer`=0 AND `id_order_status`=1 ' .
          'AND JSON_CONTAINS_PATH(`co`.`json`,\'one\',CONCAT(\'$.services."\',JSON_VALUE(`o`.`options`,\'$.product\'),\'"\')) ' .
        'LEFT JOIN `order_driver` `d` ON `d`.`id_order`=`o`.`id_order` AND `d`.`id_user`=:contractor ' .
        'LEFT JOIN `users` `cl` ON `cl`.`id_user`=`o`.`client` AND `cl`.`deleted`=0 AND JSON_VALID(`cl`.`json`) ' .
        'WHERE `co`.`id_user`=:contractor AND `co`.`deleted`=0 AND JSON_VALID(`co`.`json`) ' .
        'FOR UPDATE OF `o`,`d` FOR SHARE OF `co`,`cl`',
        [ 'order' => $order_id, 'contractor' => $context['u_id'] ],
        [ 'numeric_fields' => [
            'contractor', 'client', 'order', 'id_payment_method', 'id_order_driver_status', 'not_deleted', 'bl_client', 'bl_contractor'
          ]
        ]
      );
      if ($result === null) $die(400, 'User not found.');
      if (!$result['order']) $die(400, 'Order not found.');
      if (!$result['contractor'] || !$result['client']) $die(400, 'User not found.');
      if ($result['bl_client']) $die(400, 'Client is blacklisted.');
      if ($result['bl_contractor']) $die(400, 'User is blacklisted.');
      $payment_method = $result['id_payment_method'];
      $username = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));

      if ($payment_method === $payment_method_cash) {
        $commission = !empty(taxi::$data['site_constants']['commission_deal']['value']) ? taxi::$data['site_constants']['commission_deal']['value'] : 0;
        $commission_amount = round($price * $commission / 100, 2);
        if ($commission_amount > 0) {
          $result = $query_one(
            'SELECT `id_currency_account` AS `id`,`sum`,`id_currency_account_status` AS `status` FROM `currency_account` ' .
            'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
            [ 'user' => $context['u_id'], 'currency' => $currency ],
            [ 'numeric_fields' => ['id', 'sum', 'status'] ]
          );
          if (!$result) $die(400, 'Account not found.');
          if ($result['status'] !== $account_status_active) $die(400, 'Wrong account status.');
          if ($result['sum'] < $commission_amount) $die(400, 'Insufficient funds.');
          $account_id = $result['id'];

          $result = $query(
            'INSERT INTO `transaction`' .
            '(`from`,`sum`,`currency`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
              '`create_user`,`create_int_timestamp`) ' .
            'VALUES(:from,:amount,:currency,0,:json,:status,:type,:user,UNIX_TIMESTAMP())',
            [
              'from' => $account_id, 'amount' => $commission_amount, 'currency' => $currency,
              'json' => ['order' => $order_id],
              'status' => $transaction_status_completed, 'type' => $transaction_type_commission, 'user' => $context['u_id']
            ]
          );
          if (empty($result['id'])) $die(500, 'Database insert error.');
          $result = $query(
            'UPDATE `currency_account` SET `sum`=`sum`-:amount,`reserved`=`reserved`+:amount ' .
            'WHERE `id_currency_account`=:id',
            [ 'id' => $account_id, 'amount' => $commission_amount ]
          );
          if (empty($result['rows'])) $die(500, 'Database error.');
        }
      }
      else {
        $commission_amount = null;
      }

      if ($result['id_order_driver_status'] === null) {
        // Ещё нет предложения от этого мастера
        // Получим ID машины или создадим новую
        $car_id = $query_one(
          'SELECT `car`.`id_car` FROM `car_users` JOIN `car` ON `car_users`.`id_car`=`car`.`id_car` ' .
          'WHERE `car_users`.`id_user`=:contractor LIMIT 1 FOR SHARE',
          [ 'contractor' => $context['u_id'] ],
          [ 'numeric_fields' => ['id_car'] ]
        );
        if (!$car_id) {
          do {
            // Существует гипотетический риск коллизии в `license_plate`, хотя практически он около нуля
            try {
              $result = $query(
                'INSERT INTO `car`(`seats`,`license_plate`,`photo_link`,`json`) ' .
                'VALUES(4,LPAD(CONV(ROUND(RAND()*4503599627370496),10,36),10,\'$\'),\'\',\'{}\')',
                []
              );
              $car_id = isset($result['id']) ? $result['id'] : 0;
            }
            catch (Exception $e) {
              if ($e->getCode() !== 1062) {  // ER_DUP_ENTRY
                throw $e;
              }
            }
          } while (!$car_id);
          $result = $query(
            'INSERT INTO `car_users` VALUES(:car,:contractor,1)',
            [ 'car' => $car_id, 'contractor' => $context['u_id'] ]
          );
          // В таблице car_users нет AUTO_INCREMENT ключа
          if (empty($result['rows'])) $die(500, 'Database insert error.');
        }
        try {
          // Даже если здесь будет сбой, при закрытии соединения блокировка всё равно снимется.
          $query('DO RELEASE_LOCK(:lock)', [ 'lock' => "{$car_lock_name}_{$context['u_id']}" ]);
        }
        catch (Exception $e) {}

        $result = $query(
          'INSERT INTO `order_driver`(' .
            '`id_order`,`id_user`,`id_car`,`id_payment_method`,`sum`,`pay_datetime`,`index`,`max_rating`,`candidacy_datetime`,`appoint_datetime`,' .
            '`cancel_datetime`,`arrive_datetime`,`start_datetime`,`complete_datetime`,`id_order_driver_status`,`price_estimate`,`options`' .
          ') VALUES(' .
            ':order,:contractor,:car,:pMethod,:commission,0,' .  // id_order, id_user, id_car, id_payment_method, sum, pay_datetime
            'IFNULL((SELECT `index`+1 FROM `order_driver` `d` WHERE `id_order`=:order ORDER BY `index` DESC LIMIT 1 FOR UPDATE),1),' .  // index
            '5,NOW(0),0,0,0,' .  // max_rating, candidacy_datetime, appoint_datetime, cancel_datetime, arrive_datetime
            '0,0,1,:price,' .  // start_datetime, complete_datetime, id_order_driver_status, price_estimate
            'JSON_OBJECT(\'comment\',:comment,\'readyIn\',CAST(:readyIn AS JSON))' .  // options
          ')',
          [
            'order' => $order_id, 'contractor' => $context['u_id'], 'car' => $car_id, 'pMethod' => $payment_method,
            'commission' => $commission_amount, 'price' => $price, 'comment' => $comment, 'readyIn' => $ready_in
          ]
        );
        // В таблице order_driver нет AUTO_INCREMENT ключа
        if (empty($result['rows'])) $die(500, 'Database insert error.');

        $offer_created = true;
      }
      else {
        try {
          // Даже если здесь будет сбой, при закрытии соединения блокировка всё равно снимется.
          $query('DO RELEASE_LOCK(:lock)', [ 'lock' => "{$car_lock_name}_{$context['u_id']}" ]);
        }
        catch (Exception $e) {}

        if ($result['not_deleted'] !== 1 || $result['id_order_driver_status'] === 2) {
          // Существующее предложение удалено или отменено
          $result = $query(
            'UPDATE `order_driver` SET ' .
            '`id_payment_method`=:pMethod,' .
            '`sum`=:commission,' .
            '`candidacy_datetime`=NOW(0),' .
            '`appoint_datetime`=0,' .
            '`cancel_datetime`=0,' .
            '`arrive_datetime`=0,' .
            '`start_datetime`=0,' .
            '`complete_datetime`=0,' .
            '`id_order_driver_status`=1,' .
            '`not_deleted`=1,' .
            '`price_estimate`=:price,' .
            '`options`=JSON_OBJECT(\'comment\',:comment,\'readyIn\',CAST(:readyIn AS JSON)) ' .
            'WHERE `id_order`=:order AND `id_user`=:contractor',
            [
              'order' => $order_id, 'contractor' => $context['u_id'], 'pMethod' => $payment_method,
              'commission' => $commission_amount, 'price' => $price, 'comment' => $comment, 'readyIn' => $ready_in
            ]
          );
          if (empty($result['rows'])) $die(500, 'Database error.');
          $offer_created = true;
        }
        else {
          $offer_created = false;
        }
      }

      if ($offer_created) {
        $result = $query(
          'INSERT INTO `message`' .
          '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
          '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
          'VALUES(4,2,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype)',
          [
            'order' => $order_id,
            'user' => $context['u_id'],
            'contractor' => $context['u_id'],
            'value' => [ 'text' => "Пользователь $username откликнулся на заказ.", 'eventType' => 'CONTRACTOR_OFFER' ],
            'rtype' => $chat_recipient_type,
            'mtype' => $message_system
          ]
        );
        if (empty($result['id'])) $die(500, 'Database insert error.');

        $ret = $query(
          'UPDATE `order` SET `last_edit_datetime`=NOW(0),`last_edit_user`=:contractor WHERE `id_order`=:order',
          [ 'order' => $order_id, 'contractor' => $context['u_id'] ]
        );
        if (empty($ret['rows'])) $die(500, 'Database error.');
      }
      else {
        $ret = [ 'rows' => 0 ];
      }

      $query_commit();
      return $ret;

    // Обновить предложение мастера
    case 'updateOffer':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      if ($context['u_role'] !== 2) $die(403, 'Wrong user role.');
      // очистка исходных данных
      $order_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($order_id <= 0) $die(400, 'Order ID not set.');
      $price = isset($data['price']) ? round(floatval($data['price']), 2) : null;
      $comment = isset($data['comment']) ? trim(strval($data['comment'])) : null;
      $ready_in =
        isset($data['readyInTime']) && isset($data['readyInUnit']) ?
        [ 'value' => intval($data['readyInTime']), 'unit' => trim(strval($data['readyInUnit'])) ] :
        null;
      if ($comment === null && $price === null && $ready_in === null) $die(400, 'No data to update.');
      if ($price !== null && $price <= 0) $die(400, 'Invalid price.');

      $query_transaction();
      $result = $query_one(
        'SELECT `name`,`family`,`middle` FROM `users` WHERE `id_user`=:user AND `deleted`=0 FOR SHARE',
        [ 'user' => $context['u_id'] ]
      );
      if ($result === null) $die(400, 'User not found.');
      $username = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));

      $result = $query_one(
        'SELECT `o`.`id_payment_method`,ROUND(`d`.`sum`,2) `fee` ' .
        'FROM `order` `o` JOIN `order_driver` `d` ON `d`.`id_order`=`o`.`id_order` ' .
        'WHERE `o`.`id_order`=:order AND `d`.`id_user`=:contractor AND `o`.`only_offer`=0 AND `o`.`id_order_status`=1 ' .
          'AND `d`.`not_deleted`=1 AND `d`.`id_order_driver_status`=1 ' .
        'FOR UPDATE',
        [ 'order' => $order_id, 'contractor' => $context['u_id'] ],
        [ 'numeric_fields' => ['id_payment_method', 'fee'] ]
      );
      if (!$result) $die(400, 'Offer not found.');
      $payment_method = $result['id_payment_method'];
      $commission_amount = $old_commission = floatval($result['fee']);

      if ($payment_method === $payment_method_cash && $price !== null) {
        $commission = !empty(taxi::$data['site_constants']['commission_deal']['value']) ? taxi::$data['site_constants']['commission_deal']['value'] : 0;
        $commission_amount = round($price * $commission / 100, 2);
        if ($commission_amount !== $old_commission) {
          $result = $query_one(
            'SELECT `id_currency_account` AS `id`,`sum`,`id_currency_account_status` AS `status` FROM `currency_account` ' .
            'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
            [ 'user' => $context['u_id'], 'currency' => $currency ],
            [ 'numeric_fields' => ['id', 'sum', 'status'] ]
          );
          if (!$result) $die(400, 'Account not found.');
          if ($result['status'] !== $account_status_active) $die(400, 'Wrong account status.');
          if ($result['sum'] < $commission_amount - $old_commission) $die(400, 'Insufficient funds.');
          $account_id = $result['id'];

          if ($commission_amount > $old_commission) {
            $result = $query(
              'INSERT INTO `transaction`' .
              '(`from`,`sum`,`currency`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
                '`create_user`,`create_int_timestamp`) ' .
              'VALUES(:from,:amount,:currency,0,:json,:status,:type,:user,UNIX_TIMESTAMP())',
              [
                'from' => $account_id, 'amount' => round($commission_amount - $old_commission, 2), 'currency' => $currency,
                'json' => ['order' => $order_id],
                'status' => $transaction_status_completed, 'type' => $transaction_type_commission, 'user' => $context['u_id']
              ]
            );
            if (empty($result['id'])) $die(500, 'Database insert error.');
            $result = $query(
              'UPDATE `currency_account` SET `sum`=`sum`-:amount,`reserved`=`reserved`+:amount ' .
              'WHERE `id_currency_account`=:id',
              [ 'id' => $account_id, 'amount' => round($commission_amount - $old_commission, 2) ]
            );
            if (empty($result['rows'])) $die(500, 'Database error.');
          }
          else {
            $result = $query(
              'INSERT INTO `transaction`' .
              '(`to`,`sum`,`currency`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
                '`create_user`,`create_int_timestamp`) ' .
              'VALUES(:to,0,:currency,:amount,:json,:status,:type,:user,UNIX_TIMESTAMP())',
              [
                'to' => $account_id, 'amount' => round($old_commission - $commission_amount, 2), 'currency' => $currency,
                'json' => ['order' => $order_id],
                'status' => $transaction_status_completed, 'type' => $transaction_type_refund, 'user' => $context['u_id']
              ]
            );
            if (empty($result['id'])) $die(500, 'Database insert error.');
            $result = $query(
              'UPDATE `currency_account` SET `sum`=`sum`+:amount,`reserved`=`reserved`-:amount ' .
              'WHERE `id_currency_account`=:id',
              [ 'id' => $account_id, 'amount' => round($old_commission - $commission_amount, 2) ]
            );
            if (empty($result['rows'])) $die(500, 'Database error.');
          }
        }
      }

      $ret = $query(
        'UPDATE `order_driver` SET ' .
        ($price !== null ? '`sum`=:commission,`price_estimate`=:price' : '') .
        ($comment !== null || $ready_in !== null ?
          ($price !== null ? ',' : '') .
          '`options`=JSON_SET(`options`' .
            ($comment !== null ? ',\'$.comment\',:comment' : '') .
            ($ready_in !== null ? ',\'$.readyIn\',CAST(:readyIn AS JSON)' : '') .
          ') '
          : ''
        ) .
        'WHERE `id_order`=:order AND `id_user`=:contractor',
        [
          'order' => $order_id, 'contractor' => $context['u_id'], 'commission' => $commission_amount,
          'price' => $price, 'comment' => $comment, 'readyIn' => $ready_in
        ]
      );
      if (!isset($ret['rows'])) $die(500, 'Database error.');  // Здесь rows может быть 0

      if ($ret['rows'] > 0) {
        $result = $query(
          'INSERT INTO `message`' .
          '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
          '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
          'VALUES(4,2,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype)',
          [
            'order' => $order_id,
            'user' => $context['u_id'],
            'contractor' => $context['u_id'],
            'value' => [ 'text' => "Пользователь $username обновил своё предложение.", 'eventType' => 'OFFER_UPDATE' ],
            'rtype' => $chat_recipient_type,
            'mtype' => $message_system
          ]
        );
        if (empty($result['id'])) $die(500, 'Database insert error.');

        $result = $query(
          'UPDATE `order` SET `last_edit_datetime`=NOW(0),`last_edit_user`=:contractor WHERE `id_order`=:order',
          [ 'order' => $order_id, 'contractor' => $context['u_id'] ]
        );
        if (empty($result['rows'])) $die(500, 'Database error.');
      }

      $query_commit();
      return $ret;

    // Принять предложение мастера
    case 'acceptOffer':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      if ($context['u_role'] !== 1) $die(403, 'Wrong user role.');
      // очистка исходных данных
      $order_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($order_id <= 0) $die(400, 'Order ID not set.');
      $contractor_id = isset($data['contractor']) ? intval($data['contractor']) : 0;
      if ($contractor_id <= 0) $die(400, "Variable 'contractor' not set.");

      $query_transaction();
      $result = $query_one(
        'SELECT `o`.`id_payment_method`,ROUND(`o`.`sum`,2) `price`,`d`.`price_estimate` `d_price` ' .
        'FROM `order` `o` JOIN `order_driver` `d` ON `d`.`id_order`=`o`.`id_order` ' .
        'WHERE `o`.`id_order`=:order AND `o`.`client`=:client AND `o`.`only_offer`=0 AND `o`.`id_order_status`=1 ' .
          'AND `d`.`id_user`=:contractor AND `d`.`id_order_driver_status`=1 AND `d`.`not_deleted`=1 ' .
        'FOR UPDATE',
        [ 'order' => $order_id, 'client' => $context['u_id'], 'contractor' => $contractor_id ],
        [ 'numeric_fields' => ['id_payment_method', 'price', 'd_price'] ]
      );
      if (!$result) $die(400, 'Offer not found.');
      $payment_method = $result['id_payment_method'];
      $client_price = floatval($result['price']);
      $contractor_price = floatval($result['d_price']);

      $result = $query_one(
        'SELECT `cl`.`name` `cl_name`,`cl`.`family` `cl_fam`,`cl`.`middle` `cl_mid`,' .
          '`co`.`name` `co_name`,`co`.`family` `co_fam`,`co`.`middle` `co_mid`,' .
          'JSON_CONTAINS(`co`.`json`,CAST(`cl`.`id_user` AS JSON),\'$.blackList\') `bl_client`,' .
          'JSON_CONTAINS(`cl`.`json`,CAST(`co`.`id_user` AS JSON),\'$.blackList\') `bl_contractor` ' .
        'FROM `users` `co` ' .
        'JOIN `users` `cl` ON `cl`.`id_user`=:client AND `cl`.`deleted`=0 AND JSON_VALID(`cl`.`json`) ' .
        'WHERE `co`.`id_user`=:contractor AND `co`.`deleted`=0 AND JSON_VALID(`co`.`json`) ' .
        'FOR SHARE',
        [ 'client' => $context['u_id'], 'contractor' => $contractor_id ],
        [ 'numeric_fields' => ['bl_client', 'bl_contractor'] ]
      );
      if (!$result) $die(400, 'User not found.');
      if ($result['bl_client']) $die(400, 'User is blacklisted.');
      if ($result['bl_contractor']) $die(400, 'Contractor is blacklisted.');
      $username = join(' ', array_filter(array_map('trim', [ $result['cl_name'], $result['cl_mid'], $result['cl_fam'] ]), 'strlen'));
      $username_contractor = join(' ', array_filter(array_map('trim', [ $result['co_name'], $result['co_mid'], $result['co_fam'] ]), 'strlen'));

      if ($payment_method === $payment_method_card && $client_price !== $contractor_price) {
        $result = $query_one(
          'SELECT `id_currency_account` AS `id`,`sum`,`id_currency_account_status` AS `status` FROM `currency_account` ' .
          'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
          [ 'user' => $context['u_id'], 'currency' => $currency ],
          [ 'numeric_fields' => ['id', 'sum', 'status'] ]
        );
        if (!$result) $die(400, 'Account not found.');
        if ($result['status'] !== $account_status_active) $die(400, 'Wrong account status.');
        if ($result['sum'] < round($contractor_price - $client_price, 2)) $die(400, 'Insufficient funds.');
        $account_id = $result['id'];
        if ($contractor_price > $client_price) {
          $result = $query(
            'INSERT INTO `transaction`' .
            '(`from`,`sum`,`currency`,`commission`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
              '`create_user`,`create_int_timestamp`) ' .
            'VALUES(:from,:amount,:currency,0,:amount,:json,:status,:type,:user,UNIX_TIMESTAMP())',
            [
              'from' => $account_id, 'amount' => round($contractor_price - $client_price, 2), 'currency' => $currency,
              'json' => ['order' => $order_id],
              'status' => $transaction_status_completed, 'type' => $transaction_type_reserve, 'user' => $context['u_id']
            ]
          );
          if (empty($result['id'])) $die(500, 'Database insert error.');
          $result = $query(
            'UPDATE `currency_account` SET `sum`=`sum`-:amount,`reserved`=`reserved`+:amount ' .
            'WHERE `id_currency_account`=:id',
            [ 'id' => $account_id, 'amount' => round($contractor_price - $client_price, 2) ]
          );
          if (empty($result['rows'])) $die(500, 'Database error.');
        }
        else {
          $result = $query(
            'INSERT INTO `transaction`' .
            '(`to`,`sum`,`currency`,`commission`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
              '`create_user`,`create_int_timestamp`) ' .
            'VALUES(:to,:amount,:currency,0,:amount,:json,:status,:type,:user,UNIX_TIMESTAMP())',
            [
              'to' => $account_id, 'amount' => round($client_price - $contractor_price, 2), 'currency' => $currency,
              'json' => ['order' => $order_id],
              'status' => $transaction_status_completed, 'type' => $transaction_type_unreserve, 'user' => $context['u_id']
            ]
          );
          if (empty($result['id'])) $die(500, 'Database insert error.');
          $result = $query(
            'UPDATE `currency_account` SET `sum`=`sum`+:amount,`reserved`=`reserved`-:amount ' .
            'WHERE `id_currency_account`=:id',
            [ 'id' => $account_id, 'amount' => round($client_price - $contractor_price, 2) ]
          );
          if (empty($result['rows'])) $die(500, 'Database error.');
        }
      }

      // Отменить все прочие предложения и вернуть комиссию
      $active_drivers = $query(
        'SELECT `id_user` FROM `order_driver` ' .
        'WHERE `id_order`=:order AND `id_user`<>:contractor AND `id_order_driver_status`=1 AND `not_deleted`=1 ' .
        'FOR UPDATE',
        [ 'order' => $order_id, 'contractor' => $contractor_id ],
        [ 'numeric_fields' => ['id_user'] ]
      );

      if ($active_drivers) {
        if ($payment_method === $payment_method_cash) {
          $result = $query(
            'UPDATE (' .
              'SELECT MIN(`a1`.`id_currency_account`) AS `id_currency_account` ' .
              'FROM `currency_account` `a1` ' .
              'WHERE `a1`.`id_user` IN(:contractors) AND `a1`.`currency`=:currency ' .
              'GROUP BY `a1`.`id_user`' .
            ') `ref` ' .
            'JOIN `currency_account` `a` ON `a`.`id_currency_account`=`ref`.`id_currency_account` ' .
            'JOIN `order_driver` `d` ON `d`.`id_user`=`a`.`id_user` AND `d`.`id_order`=:order ' .
            'SET `a`.`sum`=`a`.`sum`+ROUND(`d`.`sum`,2),`a`.`reserved`=`a`.`reserved`-ROUND(`d`.`sum`,2) ' .
            'WHERE ROUND(`d`.`sum`,2)>0',
            [ 'order' => $order_id, 'contractors' => $active_drivers, 'currency' => $currency ]
          );
          if (!isset($result['rows'])) $die(500, 'Database error.');  // Здесь rows может быть 0

          $result = $query(
            'INSERT INTO `transaction`' .
            '(`to`,`sum`,`currency`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
              '`create_user`,`create_int_timestamp`) ' .
            'SELECT MIN(`a`.`id_currency_account`),0,:currency,ROUND(ANY_VALUE(`d`.`sum`),2),:json,:status,:type,:user,UNIX_TIMESTAMP() ' .
            'FROM `currency_account` `a` ' .
            'JOIN `order_driver` `d` ON `d`.`id_user`=`a`.`id_user` AND `d`.`id_order`=:order ' .
            'WHERE `a`.`id_user` IN(:contractors) AND `a`.`currency`=:currency AND ROUND(`d`.`sum`,2)>0 ' .
            'GROUP BY `a`.`id_user`',
            [
              'order' => $order_id, 'contractors' => $active_drivers, 'currency' => $currency, 'json' => ['order' => $order_id],
              'status' => $transaction_status_completed, 'type' => $transaction_type_refund, 'user' => $context['u_id']
            ]
          );
          if (!isset($result['rows'])) $die(500, 'Database error.');  // Здесь rows может быть 0
        }

        $result = $query(
          'UPDATE `order_driver` SET `id_order_driver_status`=2,`cancel_reason`=\'Canceled by system.\',`cancel_datetime`=NOW(0) ' .
          'WHERE `id_order`=:order AND `id_user` IN(:contractors)',
          [ 'order' => $order_id, 'contractors' => $active_drivers ]
        );
        if (empty($result['rows'])) $die(500, 'Database error.');

        $result = $query(
          'INSERT INTO `message`' .
          '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
            '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
          'SELECT 4,2,CONCAT(:order,\':\',`c`.`id`),:rtype,\'\',:value,0,NOW(0),:user,:mtype ' .
          'FROM JSON_TABLE(' .
            'JSON_ARRAY(:contractors),\'$[*]\' ' .
            'COLUMNS(`id` INT PATH \'$\')' .
          ') AS `c`',
          [
            'order' => $order_id,
            'user' => $context['u_id'],
            'contractors' => $active_drivers,
            'rtype' => $chat_recipient_type,
            'mtype' => $message_system,
            'value' => [
              'text' => "Пользователь $username выбрал другого исполнителя.",
              'eventType' => 'ORDER_CANCEL'
            ]
          ]
        );
        if (empty($result['rows']) || $result['rows'] !== count($active_drivers)) $die(500, 'Database insert error.');
      }

      $ret = $query(
        'UPDATE `order` `o` JOIN `order_driver` `d` ON `d`.`id_order`=`o`.`id_order` ' .
        'SET `o`.`price_estimate`=`d`.`price_estimate`,`o`.`id_order_status`=2,`o`.`last_edit_datetime`=NOW(0),' .
          '`o`.`last_edit_user`=:client,`o`.`approve_datetime`=NOW(0),`d`.`appoint_datetime`=NOW(0),`d`.`id_order_driver_status`=3 ' .
        'WHERE `o`.`id_order`=:order AND `d`.`id_user`=:contractor',
        [ 'order' => $order_id, 'client' => $context['u_id'], 'contractor' => $contractor_id ]
      );
      if (empty($ret['rows'])) $die(400, 'Offer not found.');

      $result = $query(
        'INSERT INTO `message`' .
        '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
        '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
        'VALUES(4,2,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype)',
        [
          'order' => $order_id,
          'user' => $context['u_id'],
          'contractor' => $contractor_id,
          'value' => [ 'text' => "Пользователь $username выбрал исполнителя $username_contractor.", 'eventType' => 'ORDER_APPOINT' ],
          'rtype' => $chat_recipient_type,
          'mtype' => $message_system
        ]
      );
      if (empty($result['id'])) $die(500, 'Database insert error.');

      $query_commit();
      return $ret;

    // Начать работу над заказом
    case 'startOrderWork':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      if ($context['u_role'] !== 2) $die(403, 'Wrong user role.');
      // очистка исходных данных
      $order_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($order_id <= 0) $die(400, 'Order ID not set.');

      $query_transaction();
      $result = $query_one(
        'SELECT `name`,`family`,`middle` FROM `users` WHERE `id_user`=:user AND `deleted`=0 FOR SHARE',
        [ 'user' => $context['u_id'] ]
      );
      if ($result === null) $die(400, 'User not found.');
      $username = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));

      $ret = $query(
        'UPDATE `order` `o` JOIN `order_driver` `d` ON `d`.`id_order`=`o`.`id_order` ' .
        'SET `last_edit_datetime`=NOW(0),`last_edit_user`=:contractor,`start_datetime`=NOW(0),`id_order_driver_status`=5 ' .
        'WHERE `o`.`id_order`=:order AND `id_order_status`=2 AND `d`.`id_user`=:contractor ' .
          'AND `not_deleted`=1 AND `id_order_driver_status`=3 ',
        [ 'order' => $order_id, 'contractor' => $context['u_id'] ]
      );
      if (empty($ret['rows'])) $die(400, 'Order not found.');

      $result = $query(
        'INSERT INTO `message`' .
        '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
        '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
        'VALUES(4,2,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype)',
        [
          'order' => $order_id,
          'user' => $context['u_id'],
          'contractor' => $context['u_id'],
          'value' => [ 'text' => "Пользователь $username приступил к работе.", 'eventType' => 'ORDER_START' ],
          'rtype' => $chat_recipient_type,
          'mtype' => $message_system
        ]
      );
      if (empty($result['id'])) $die(500, 'Database insert error.');

      $query_commit();
      return $ret;

    // Завершить работу над заказом
    case 'finishOrderWork':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      if ($context['u_role'] !== 2) $die(403, 'Wrong user role.');
      // очистка исходных данных
      $order_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($order_id <= 0) $die(400, 'Order ID not set.');

      $query_transaction();
      $result = $query_one(
        'SELECT `name`,`family`,`middle` FROM `users` WHERE `id_user`=:user AND `deleted`=0 FOR SHARE',
        [ 'user' => $context['u_id'] ]
      );
      if ($result === null) $die(400, 'User not found.');
      $username = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));

      $ret = $query(
        'UPDATE `order` `o` JOIN `order_driver` `d` ON `d`.`id_order`=`o`.`id_order` ' .
        'SET `last_edit_datetime`=NOW(0),`last_edit_user`=:contractor,`d`.`complete_datetime`=NOW(0),`id_order_driver_status`=6 ' .
        'WHERE `o`.`id_order`=:order AND `id_order_status`=2 AND `d`.`id_user`=:contractor ' .
          'AND `not_deleted`=1 AND `id_order_driver_status`=5 AND NOT JSON_CONTAINS_PATH(`o`.`options`,\'one\',\'$.cancelRequestedBy\') ',
        [ 'order' => $order_id, 'contractor' => $context['u_id'] ]
      );
      if (empty($ret['rows'])) $die(400, 'Order not found.');

      $result = $query(
        'INSERT INTO `message`' .
        '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
        '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
        'VALUES(4,2,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype)',
        [
          'order' => $order_id,
          'user' => $context['u_id'],
          'contractor' => $context['u_id'],
          'value' => [ 'text' => "Пользователь $username завершил работу.", 'eventType' => 'ORDER_FINISH' ],
          'rtype' => $chat_recipient_type,
          'mtype' => $message_system
        ]
      );
      if (empty($result['id'])) $die(500, 'Database insert error.');

      $query_commit();
      return $ret;

    // Подтвердить завершение заказа
    case 'completeOrder':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      if ($context['u_role'] !== 1) $die(403, 'Wrong user role.');
      // очистка исходных данных
      $order_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($order_id <= 0) $die(400, 'Order ID not set.');

      $query_transaction();
      $result = $query_one(
        'SELECT `name`,`family`,`middle` FROM `users` WHERE `id_user`=:user AND `deleted`=0 FOR SHARE',
        [ 'user' => $context['u_id'] ]
      );
      if ($result === null) $die(400, 'User not found.');
      $username = join(' ', array_filter(array_map('trim', [ $result['name'], $result['middle'], $result['family'] ]), 'strlen'));

      $result = $query_one(
        'SELECT `o`.`id_payment_method`,`o`.`price_estimate`,`d`.`id_user`,ROUND(`d`.`sum`,2) `fee` ' .
        'FROM `order` `o` JOIN `order_driver` `d` ON `d`.`id_order`=`o`.`id_order` ' .
        'WHERE `o`.`id_order`=:order AND `client`=:client AND `id_order_status`=2 ' .
          'AND `not_deleted`=1 AND `id_order_driver_status`=6 ' .
        'FOR UPDATE OF `o` FOR SHARE OF `d`',
        [ 'order' => $order_id, 'client' => $context['u_id'] ],
        [ 'numeric_fields' => ['id_payment_method', 'price_estimate', 'id_user'] ]
      );
      if (!$result) $die(400, 'Order not found.');
      $payment_method = $result['id_payment_method'];
      $price = floatval($result['price_estimate']);
      $contractor = $result['id_user'];
      $commission_amount = $result['fee'];

      if ($payment_method === $payment_method_card) {
        $account_id = $query_one(
          'SELECT `id_currency_account` AS `id` FROM `currency_account` ' .
          'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
          [ 'user' => $context['u_id'], 'currency' => $currency ],
          [ 'numeric_fields' => ['id'] ]
        );
        if (!$account_id) $die(400, 'Account not found.');

        // Блокировка нужна, чтобы не создать баланс пользователя дважды
        $result = $query_one(
          'SELECT GET_LOCK(:lock,5) `lock`',
          [ 'lock' => "{$account_lock_name}_{$contractor}" ],
          [ 'numeric_fields' => ['lock'] ]
        );
        if (!$result) $die(500, 'Database lock error.');
        $contractor_account_id = $query_one(
          'SELECT `id_currency_account` AS `id` FROM `currency_account` ' .
          'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
          [ 'user' => $contractor, 'currency' => $currency ],
          [ 'numeric_fields' => ['id'] ]
        );
        if (!$contractor_account_id) {
          $result = $query(
            'INSERT INTO `currency_account`(`id_user`,`sum`,`reserved`,`currency`,`json`,`id_currency_account_status`,`create_user`,`create_int_timestamp`) ' .
            'VALUES(:user,0,0,:currency,\'{}\',:status,:user,UNIX_TIMESTAMP())',
            [ 'user' => $contractor, 'currency' => $currency, 'status' => $account_status_active ]
          );
          if (empty($result['id'])) $die(500, 'Database insert error.');
          $contractor_account_id = $result['id'];
        }
        // Снимаем блокировку после получения аккаунта
        try {
          // Даже если здесь будет сбой, при закрытии соединения блокировка всё равно снимется.
          $query('DO RELEASE_LOCK(:lock)', [ 'lock' => "{$account_lock_name}_{$contractor}" ]);
        }
        catch (Exception $e) {}

        $commission = !empty(taxi::$data['site_constants']['commission_deal']['value']) ? taxi::$data['site_constants']['commission_deal']['value'] : 0;
        $payout_amount = round($price * (1 - $commission / 100), 2);
        $result = $query(
          'INSERT INTO `transaction`' .
          '(`to`,`sum`,`currency`,`commission`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,' .
            '`create_user`,`create_int_timestamp`) ' .
          'VALUES(:to,:amount,:currency,:commission,:total,:json,:status,:type,:user,UNIX_TIMESTAMP())',
          [
            'to' => $contractor_account_id, 'amount' => $price, 'currency' => $currency, 'commission' => $commission,
            'total' => $payout_amount, 'json' => ['order' => $order_id],
            'status' => $transaction_status_completed, 'type' => $transaction_type_payment, 'user' => $context['u_id']
          ]
        );
        if (empty($result['id'])) $die(500, 'Database insert error.');
        $result = $query(
          'UPDATE `currency_account` SET `reserved`=`reserved`-:amount ' .
          'WHERE `id_currency_account`=:id',
          [ 'id' => $account_id, 'amount' => $price ]
        );
        if (empty($result['rows'])) $die(500, 'Database error.');
        $result = $query(
          'UPDATE `currency_account` SET `sum`=`sum`+:amount ' .
          'WHERE `id_currency_account`=:id',
          [ 'id' => $contractor_account_id, 'amount' => $payout_amount ]
        );
        if (empty($result['rows'])) $die(500, 'Database error.');
      }
      elseif ($commission_amount) {
        $contractor_account_id = $query_one(
          'SELECT `id_currency_account` AS `id` FROM `currency_account` ' .
          'WHERE `id_user`=:user AND `currency`=:currency ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
          [ 'user' => $contractor, 'currency' => $currency ],
          [ 'numeric_fields' => ['id'] ]
        );
        if (!$contractor_account_id) $die(400, 'Account not found.');
        $result = $query(
          'UPDATE `currency_account` SET `reserved`=`reserved`-:amount ' .
          'WHERE `id_currency_account`=:id',
          [ 'id' => $contractor_account_id, 'amount' => $commission_amount ]
        );
        if (empty($result['rows'])) $die(500, 'Database error.');
      }

      $ret = $query(
        'UPDATE `order` SET `last_edit_datetime`=NOW(0),`last_edit_user`=:client,`complete_datetime`=NOW(0),`id_order_status`=4 ' .
        'WHERE `id_order`=:order',
        [ 'order' => $order_id, 'client' => $context['u_id'] ]
      );
      if (empty($ret['rows'])) $die(400, 'Order not found.');

      $result = $query(
        'INSERT INTO `message`' .
        '(`sender_owner`,`sender_owner_type`,`recipient_owner`,`recipient_owner_type`,`name`,`value`,' .
        '`last_edit_datetime`,`create_datetime`,`create_user`,`id_message_type`) ' .
        'VALUES(4,2,CONCAT(:order,\':\',:contractor),:rtype,\'\',:value,0,NOW(0),:user,:mtype)',
        [
          'order' => $order_id,
          'user' => $context['u_id'],
          'contractor' => $contractor,
          'value' => [ 'text' => "Пользователь $username подтвердил выполнение работы.", 'eventType' => 'ORDER_COMPLETE' ],
          'rtype' => $chat_recipient_type,
          'mtype' => $message_system
        ]
      );
      if (empty($result['id'])) $die(500, 'Database insert error.');

      $query_commit();
      return $ret;

    // ================================================
    //                  Сообщения/чаты
    // ================================================

    // Получить список активных чатов для пользователя
    case 'getActiveChatIds':
      $data['rtype'] = $chat_recipient_type;
      $sql = 'SELECT CONCAT(`order`,\':\',`contractor`) AS `id`' .
                'FROM (' .
                  'SELECT ' .
                    '`o`.`id_order` AS `order`,' .
                    '`o`.`options` AS `o_options`,' .
                    'IFNULL(`d`.`id_user`,`ds`.`id_user`) AS `contractor`,' .
                    '`d`.`options` AS `d_options`,' .
                    '`ds`.`order_select_type`,' .
                    'EXISTS(' .
                      'SELECT 1 FROM `message` `m` ' .
                      'LEFT JOIN `messages_read` `r` ' .
                        'ON `r`.`id_message`=`m`.`id_message` ' .
                        'AND `r`.`id_user`=:u_id ' .
                      'WHERE `m`.`recipient_owner_type`=:rtype ' .
                        'AND `m`.`recipient_owner`=CONCAT(`o`.`id_order`,\':\',IFNULL(`d`.`id_user`,`ds`.`id_user`)) ' .
                        'AND `m`.`active_status`>0 ' .
                        'AND (`m`.`sender_owner`<>:u_id OR `m`.`sender_owner_type`<>1) ' .
                        'AND `r`.`id_message` IS NULL' .
                    ') AS `has_unread` ' .
                  ($context['u_role'] === 2 ?
                    'FROM (' .
                     'SELECT `id_order`,`id_user` FROM `order_driver` `d` ' .
                     'WHERE `d`.`id_user`=:u_id AND `id_order_driver_status` IN(1,2,3,4,5,6) AND `not_deleted`=1 ' .
                     'UNION ' .
                     'SELECT `id_order`,`id_user` FROM `order_driver_select` `ds` ' .
                     'WHERE `ds`.`id_user`=:u_id' .
                    ') `uids` ' .
                    'JOIN `order` `o` ON `o`.`id_order`=`uids`.`id_order` '
                  :
                    'FROM `order` `o` ' .
                    'JOIN LATERAL (' .
                     'SELECT `id_order`,`id_user` FROM `order_driver` `d` ' .
                     'WHERE `d`.`id_order`=`o`.`id_order` AND `id_order_driver_status` IN(1,2,3,4,5,6) AND `not_deleted`=1 ' .
                     'UNION ' .
                     'SELECT `id_order`,`id_user` FROM `order_driver_select` `ds` ' .
                     'WHERE `ds`.`id_order`=`o`.`id_order`' .
                    ') `uids` '
                  ) .
                  'LEFT JOIN `order_driver` `d` '.
                    'ON `d`.`id_order`=`o`.`id_order` ' .
                    'AND `d`.`id_user`=`uids`.`id_user` ' .
                    'AND `d`.`id_order_driver_status` IN(1,2,3,4,5,6) ' .
                    'AND `d`.`not_deleted`=1 ' .
                  'LEFT JOIN `order_driver_select` `ds` ' .
                    'ON `ds`.`id_order`=`o`.`id_order` ' .
                    'AND `ds`.`id_user`=`uids`.`id_user` ' .
                  'WHERE `o`.`id_order_status` IN(1,2,3,4,5,6) ' .
                    ($context['u_role'] === 2 ? '' : 'AND `o`.`client`=:u_id ') .
                  'GROUP BY `contractor`,`o`.`id_order` ' .
                  'HAVING `has_unread`>0 ' .
                    'OR ' .
                    ($context['u_role'] === 2 ?
                      'JSON_CONTAINS(IF(JSON_VALID(`d`.`options`),`d`.`options`,NULL),\'{"chatOpen":true}\',\'$\') ' .
                      'OR `ds`.`order_select_type`=\'Active\''
                    :
                      'JSON_CONTAINS(IF(JSON_VALID(`o`.`options`),`o`.`options`,NULL),CAST(`contractor` AS JSON),\'$.chatOpen\')'
                    ) .
                ') `inner`';
      return $query($sql, $data);

    // Получить данные чатов по `id`
    case 'getChats':
      $data['rtype'] = $chat_recipient_type;
      $sql = 'SELECT ' .
                  '`o`.`id_order` AS `order`,' .
                  '`o`.`client` AS `client`,' .
                  'IFNULL(`d`.`id_user`,`ds`.`id_user`) AS `contractor`,' .
                  'IFNULL(SUM(' .
                    '`m`.`id_message` IS NOT NULL ' .
                    'AND (`m`.`sender_owner`<>:u_id OR `m`.`sender_owner_type`<>1) ' .
                    'AND `r`.`id_message` IS NULL' .
                  '),0) AS `unread_count`,' .
                  'MIN(IF(' .
                    '`m`.`id_message` IS NOT NULL ' .
                    'AND (`m`.`sender_owner`<>:u_id OR `m`.`sender_owner_type`<>1) ' .
                    'AND `r`.`id_message` IS NULL,' .
                    '`m`.`id_message`,' .
                    'NULL' .
                  ')) AS `first_unread`,' .
                  'DATE_FORMAT(CONVERT_TZ(GREATEST(MAX(`m`.`create_datetime`),MAX(`m`.`last_edit_datetime`)),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `last_time`,' .
                  ($context['u_role'] === 2 ?
                    '(' .
                      'JSON_CONTAINS(IF(JSON_VALID(`d`.`options`),`d`.`options`,NULL),\'{"chatOpen":true}\',\'$\') ' .
                      'OR `ds`.`order_select_type`=\'Active\'' .
                    ')'
                  :
                    'JSON_CONTAINS(' .
                      'IF(JSON_VALID(`o`.`options`),`o`.`options`,NULL),' .
                      'CAST(IFNULL(`d`.`id_user`,`ds`.`id_user`) AS JSON),' .
                      '\'$.chatOpen\'' .
                    ')'
                  ) . ' AS `is_open` ' .
                'FROM JSON_TABLE(' .
                  'JSON_ARRAY(:ids),\'$[*]\' ' .
                  'COLUMNS(`id` VARCHAR(255) PATH \'$\')' .
                ') AS `ids` ' .
                'JOIN `order` `o` ' .
                  'ON `o`.`id_order`=SUBSTRING_INDEX(`ids`.`id`,\':\',1) ' .
                'LEFT JOIN `order_driver` `d` ' .
                  'ON `d`.`id_user`=SUBSTRING_INDEX(`ids`.`id`,\':\',-1) ' .
                  'AND `d`.`id_order`=`o`.`id_order` ' .
                  'AND `d`.`id_order_driver_status` IN(1,2,3,4,5,6) ' .
                  'AND `d`.`not_deleted`=1 ' .
                'LEFT JOIN `order_driver_select` `ds` ' .
                  'ON `ds`.`id_user`=SUBSTRING_INDEX(`ids`.`id`,\':\',-1) ' .
                  'AND `ds`.`id_order`=`o`.`id_order` ' .
                'LEFT JOIN `message` `m` ' .
                  'ON `m`.`recipient_owner_type`=:rtype ' .
                  'AND `m`.`recipient_owner`=`ids`.`id` ' .
                  'AND `m`.`active_status`>0 ' .
                'LEFT JOIN `messages_read` `r` ' .
                  'ON `r`.`id_message`=`m`.`id_message` ' .
                  'AND `r`.`id_user`=:u_id ' .
                'WHERE `o`.`id_order_status` IN(1,2,3,4,5,6) ' .
                  'AND (`d`.`id_user` IS NOT NULL OR `ds`.`id_user` IS NOT NULL) ' .
                  'AND ' .
                    ($context['u_role'] === 2 ?
                      '(`d`.`id_user`=:u_id OR `ds`.`id_user`=:u_id)' :
                      '`o`.`client`=:u_id'
                    ) . ' ' .
                'GROUP BY `ids`.`id`';
      $numeric_fields = ['order', 'client', 'contractor', 'unread_count', 'first_unread', 'is_open'];
      return $query($sql, $data, [ 'numeric_fields' => $numeric_fields ]);

    // Получить id всех сообщений в чате
    case 'getMessageIds':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      $chat_id = isset($data['chatId']) ? trim(strval($data['chatId'])) : '';
      if (!$chat_id) $die(400, 'Chat ID not set.');
      list ($order_id, $contractor_id) = explode(':', $chat_id);
      $order_id = intval($order_id);
      $contractor_id = intval($contractor_id);
      if ($order_id <= 0 || $contractor_id <= 0) $die(400, 'Invalid chat ID.');
      if ($context['u_role'] === 2 && $contractor_id !== $context['u_id']) $die(400, 'Invalid chat ID.');
      $valid_types = [ $message_regular, $message_system, $message_audio, $message_file, $message_dispute ];
      $messages = $query(
        'SELECT `id_message` ' .
        'FROM `message` ' .
        'JOIN `order` `o` ON `id_order`=:order ' .
        'WHERE `recipient_owner_type`=:rtype ' .
          'AND `recipient_owner`=:chatId ' .
          'AND `id_message_type` IN(:types) ' .
          'AND `active_status`>0 ' .
          ($context['u_role'] === 1 ? 'AND `o`.`client`=:user ' : '') .
        'ORDER BY `id_message` ASC',
        [ 'user' => $context['u_id'], 'chatId' => $chat_id, 'order' => $order_id, 'rtype' => $chat_recipient_type, 'types' => $valid_types ],
        [ 'numeric_fields' => ['id_message'] ]
      );
      $time = $query_one('SELECT NOW(0) AS `server_time`', []);
      return [ 'messages' => $messages, 'server_time' => $time ];

    // Получить id всех сообщений в чате, обновлённых с заданного момента времени
    case 'getUpdatedMessageIds':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      $chat_id = isset($data['chatId']) ? trim(strval($data['chatId'])) : '';
      if (!$chat_id) $die(400, 'Chat ID not set.');
      list ($order_id, $contractor_id) = explode(':', $chat_id);
      $order_id = intval($order_id);
      $contractor_id = intval($contractor_id);
      if ($order_id <= 0 || $contractor_id <= 0) $die(400, 'Invalid chat ID.');
      if ($context['u_role'] === 2 && $contractor_id !== $context['u_id']) $die(400, 'Invalid chat ID.');
      $since = isset($data['since']) ? strval($data['since']) : '';
      if (!$since) $die(400, 'Since time not set.');
      $valid_types = [ $message_regular, $message_system, $message_audio, $message_file, $message_dispute ];
      $messages = $query(
        'SELECT `m`.`id_message` `id`,IF(`m`.`active_status`=0,1,0) `del` ' .
        'FROM `message` `m`' .
        'JOIN `order` `o` ON `o`.`id_order`=:order ' .
        'LEFT JOIN `messages_read` `r1` ' .
          'ON `r1`.`id_message`=`m`.`id_message` ' .
          'AND `r1`.`id_user`=:user ' .
        'LEFT JOIN `messages_read` `r2` ' .
          'ON `r2`.`id_message`=`m`.`id_message` ' .
          'AND `r2`.`id_user`=' . ($context['u_role'] === 2 ? '`o`.`client` ' : ':contractor ') .
        'WHERE `m`.`recipient_owner_type`=:rtype ' .
          'AND `m`.`recipient_owner`=:chatId ' .
          'AND `m`.`id_message_type` IN(:types) ' .
          ($context['u_role'] !== 2 ? 'AND `o`.`client`=:user ': '') .
          'AND GREATEST(`m`.`create_datetime`,`m`.`last_edit_datetime`,IFNULL(`r1`.`read`,0),IFNULL(`r2`.`read`,0))>:since ' .
        'ORDER BY `m`.`id_message` ASC',
        [
          'user' => $context['u_id'], 'chatId' => $chat_id, 'order' => $order_id, 'contractor' => $contractor_id,
          'rtype' => $chat_recipient_type, 'types' => $valid_types, 'since' => $since
        ],
        [ 'numeric_fields' => ['id', 'del'] ]
      );
      $time = $query_one('SELECT NOW(0) AS `server_time`', []);
      return [ 'messages' => $messages, 'server_time' => $time ];

    // Получить сообщения по списку id
    case 'getMessages':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      $data['rtype'] = $chat_recipient_type;
      $data['regular'] = $message_regular;
      $data['system'] = $message_system;
      $data['audio'] = $message_audio;
      $data['file'] = $message_file;
      $data['dispute'] = $message_dispute;
      $data['allTypes'] = [ $message_regular, $message_system, $message_audio, $message_file, $message_dispute ];
      $sql = 'SELECT `m`.`id_message`  AS `id`,' .
                '`m`.`recipient_owner` AS `chat_id`,' .
                'IF(`m`.`sender_owner_type`=1,`m`.`sender_owner`,NULL) AS `from`,' .
                'CASE ' .
                  'WHEN `m`.`id_message_type`=:regular OR `m`.`id_message_type`=:dispute THEN `m`.`value` ' .
                  'WHEN `m`.`id_message_type`=:system THEN JSON_VALUE(`m`.`value`,\'$.text\' RETURNING CHAR(65535)) ELSE NULL END AS `text`,' .
                'CASE WHEN `m`.`id_message_type`=:system THEN JSON_VALUE(`m`.`value`,\'$.eventType\') ELSE NULL END AS `event_type`,' .
                'CASE WHEN `m`.`id_message_type`=:audio THEN JSON_VALUE(`m`.`value`,\'$.audio\') ELSE NULL END AS `audio_id`,' .
                'CASE WHEN `m`.`id_message_type`=:file THEN JSON_VALUE(`m`.`value`,\'$.caption\' RETURNING CHAR(65535)) ELSE NULL END AS `caption`,' .
                'CASE WHEN `m`.`id_message_type`=:file THEN JSON_VALUE(`m`.`value`,\'$.file\') ELSE NULL END AS `file_id`,' .
                'CASE WHEN `m`.`id_message_type`=:file THEN JSON_VALUE(`d`.`json`,\'$.name\' RETURNING CHAR(4096)) ELSE NULL END AS `file_name`,' .
                'CASE WHEN `m`.`id_message_type`=:file THEN JSON_VALUE(`d`.`json`,\'$.size\') ELSE NULL END AS `file_size`,' .
                'JSON_VALUE(`d`.`json`,\'$.type\' RETURNING CHAR(4096)) AS `file_type`,' .
                'DATE_FORMAT(CONVERT_TZ(`m`.`last_edit_datetime`,@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `modified`,' .
                '`m`.`last_edit_user` AS `editor`,' .
                'DATE_FORMAT(CONVERT_TZ(`m`.`create_datetime`,@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `created`,' .
                '`m`.`create_user` AS `author`,' .
                '`m`.`id_message_type` AS `type`,' .
                '`m`.`id_message_upper` AS `related`,' .
                '(`m`.`sender_owner`<>:u_id OR `m`.`sender_owner_type`<>1) AND `r1`.`id_message` IS NULL AS `unread`,' .
                '`r2`.`read` AS `partner_read_time`,' .
                '`m`.`id_message_type` IN(:regular,:file) ' .
                  'AND `m`.`sender_owner`=:u_id ' .
                  'AND `m`.`sender_owner_type`=1 ' .
                  'AND `m`.`create_datetime`>NOW()-INTERVAL 25 HOUR ' .
                'AS `editable`,' .
                '`m`.`id_message_type` IN(:regular,:audio,:file) ' .
                  'AND `m`.`sender_owner`=:u_id ' .
                  'AND `m`.`sender_owner_type`=1 ' .
                  'AND `m`.`create_datetime`>NOW()-INTERVAL 25 HOUR ' .
                'AS `deletable` ' .
              'FROM `message` `m` ' .
              'JOIN `order` `o` ON `o`.`id_order`=SUBSTRING_INDEX(`recipient_owner`,\':\',1) ' .
              'LEFT JOIN `dropbox_link` `d` ON `id_dropbox_link`=' .
                'CASE WHEN `m`.`id_message_type`=:file THEN JSON_VALUE(`m`.`value`,\'$.file\') ' .
                'WHEN `m`.`id_message_type`=:audio THEN JSON_VALUE(`m`.`value`,\'$.audio\') ' .
                'ELSE NULL END ' .
              'LEFT JOIN `messages_read` `r1` ' .
                'ON `r1`.`id_message`=`m`.`id_message` ' .
                'AND `r1`.`id_user`=:u_id ' .
              'LEFT JOIN `messages_read` `r2` ' .
                'ON `m`.`sender_owner`=:u_id AND `m`.`sender_owner_type`=1 ' .
                'AND `r2`.`id_message`=`m`.`id_message`' .
                'AND `r2`.`id_user`=' . ($context['u_role'] === 2 ? '`o`.`client` ' : 'SUBSTRING_INDEX(`m`.`recipient_owner`,\':\',-1) ') .
              'WHERE `m`.`id_message` IN(:ids) ' .
                  ($context['u_role'] === 2 ?
                    'AND SUBSTRING_INDEX(`m`.`recipient_owner`,\':\',-1)=:u_id '
                  :
                    'AND `o`.`client`=:u_id '
                  ) .
                'AND `m`.`active_status`>0 ' .
                'AND `m`.`recipient_owner_type`=:rtype ' .
                'AND `m`.`id_message_type` IN(:allTypes)';
      $numeric_fields = ['id', 'from', 'editor', 'author', 'type', 'audio_id', 'file_id', 'file_size', 'related', 'unread', 'editable', 'deletable'];
      $result = $query($sql, $data, [ 'numeric_fields' => $numeric_fields ]);
      $ret = [];
      foreach ($result as $message) {
        $ret[] = array_filter($message, function($value) { return $value !== null; });
      }

      return $ret;

    // Пометить сообщения прочитанными
    case 'markMessagesAsRead':
      $data['rtype'] = $chat_recipient_type;
      $data['types'] = [ $message_regular, $message_system, $message_audio, $message_file, $message_dispute ];
      $sql = 'INSERT IGNORE INTO `messages_read` ' .
                'SELECT `m`.`id_message`,' .
                  ':u_id AS `id_user`,' .
                  'NOW(0) AS `read` ' .
                'FROM `message` `m` ' .
                'JOIN `order` `o` ON `o`.`id_order`=SUBSTRING_INDEX(`recipient_owner`,\':\',1) ' .
                'WHERE `m`.`id_message` IN(:ids) ' .
                  ($context['u_role'] === 2 ?
                    'AND SUBSTRING_INDEX(`m`.`recipient_owner`,\':\',-1)=:u_id '
                  :
                    'AND `o`.`client`=:u_id '
                  ) .
                  'AND (`m`.`sender_owner`<>:u_id OR `m`.`sender_owner_type`<>1) ' .
                  'AND `m`.`active_status`>0 ' .
                  'AND `m`.`recipient_owner_type`=:rtype ' .
                  'AND `m`.`id_message_type` IN(:types)';
      return $query($sql, $data);

    // Пометить все сообщения в чате прочитанными
    case 'markAllAsRead':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      $chat_id = isset($data['id']) ? strval($data['id']) : '';
      if (!$chat_id) $die(400, 'Chat ID not set.');
      list ($order_id, $contractor_id) = explode(':', $chat_id);
      $order_id = intval($order_id);
      $contractor_id = intval($contractor_id);
      if ($order_id <= 0 || $contractor_id <= 0) $die(400, 'Invalid chat ID.');
      if ($context['u_role'] === 2 && $contractor_id !== $context['u_id']) $die(400, 'Invalid chat ID.');
      $valid_types = [ $message_regular, $message_system, $message_audio, $message_file, $message_dispute ];

      $query_transaction();
      $result = $query_one(
        'SELECT `client` FROM `order` WHERE `id_order`=:order FOR SHARE',
        [ 'order' => $order_id ],
        [ 'numeric_fields' => ['client'] ]
      );
      if (empty($result) || ($context['u_role'] !== 2 && $result !== $context['u_id'])) $die(400, 'Invalid chat ID.');
      $ret = $query(
        'SELECT `m`.`id_message` FROM `message` `m` ' .
        'LEFT JOIN `messages_read` `r` ON `r`.`id_message`=`m`.`id_message` AND `id_user`=:user ' .
        'WHERE `m`.`recipient_owner`=CONCAT(:order,\':\',:contractor) ' .
          'AND (`m`.`sender_owner`<>:user OR `m`.`sender_owner_type`<>1) ' .
          'AND `m`.`active_status`>0 ' .
          'AND `m`.`recipient_owner_type`=:rtype ' .
          'AND `m`.`id_message_type` IN(:types) ' .
          'AND `r`.`id_message` IS NULL ' .
        'FOR UPDATE OF `r` FOR SHARE OF `m`',
        [ 'user' => $context['u_id'], 'order' => $order_id, 'contractor' => $contractor_id, 'rtype' => $chat_recipient_type, 'types' => $valid_types ],
        [ 'numeric_fields' => ['id_message'] ]
      );
      if ($ret) {
        $values = [];
        foreach ($ret as $id) {
          $values[] = "($id,:user,NOW(0))";
        }
        $result = $query(
          'INSERT INTO `messages_read` VALUES' . join(',', $values),
          [ 'user' => $context['u_id'] ]
        );
        if (empty($result['rows'])) $die(500, 'Database insert error.');
      }
      $query_commit();

      return $ret;

    // Добавить сообщение
    case 'postMessage':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      // очистка исходных данных
      $chat_id = isset($data['chatId']) ? trim(strval($data['chatId'])) : '';
      if (!$chat_id) $die(400, 'Chat ID not set.');
      list ($order_id, $contractor_id) = explode(':', $chat_id);
      $order_id = intval($order_id);
      $contractor_id = intval($contractor_id);
      if ($order_id <= 0 || $contractor_id <= 0) $die(400, 'Invalid chat ID.');
      if ($context['u_role'] === 2 && $contractor_id !== $context['u_id']) $die(400, 'Invalid chat ID.');
      $mtype = isset($data['type']) ? intval($data['type']) : 1;
      if ($mtype !== $message_regular && $mtype !== $message_audio && $mtype !== $message_file) $die(400, 'Invalid message type.');
      $text = isset($data['text']) ? trim(strval($data['text'])) : '';
      if ($mtype === $message_regular && !$text) $die(400, 'Text not set.');
      $reply_to = isset($data['replyTo']) ? intval($data['replyTo']) : null;
      if ($mtype !== $message_regular) {
        if (empty($context['files']['attachment'])) $die(400, 'Attachment not set.');
        $file = $context['files']['attachment'];
        if (empty($file['tmp_name'])) $die(400, 'Invalid attachment.');
        if (
          $mtype === $message_audio &&
          $file['type'] !== 'audio/mp4' &&
          $file['type'] !== 'audio/aac' &&
          $file['type'] !== 'audio/webm' &&
          $file['type'] !== 'audio/webm;codecs=opus' &&
          $file['type'] !== 'audio/ogg' &&
          $file['type'] !== 'audio/ogg;codecs=opus'
        ) $die(400, 'Invalid audio.');
      }
      else {
        $file = null;
      }
      $reply_valid_types = [ $message_regular, $message_audio, $message_file, $message_dispute ];

      // Проверка прав доступа
      $result = $query_one(
        'SELECT ' .
          'JSON_CONTAINS(`u1`.`json`,CAST(`u2`.`id_user` AS JSON),\'$.blackList\') AS `bl_client`,' .
          'JSON_CONTAINS(`u2`.`json`,CAST(`u1`.`id_user` AS JSON),\'$.blackList\') AS `bl_contractor` ' .
        'FROM `order` `o` ' .
        'JOIN `users` `u1` ON `u1`.`id_user`=`o`.`client` ' .
        'JOIN `users` `u2` ' .
        'WHERE `o`.`id_order`=:order ' .
          'AND `u2`.`id_user`=:contractor ' .
          'AND JSON_VALID(`u1`.`json`) ' .
          'AND JSON_VALID(`u2`.`json`) ' .
          'AND (' .
            'EXISTS(' .
              'SELECT 1 FROM `order_driver` `d` ' .
              'WHERE `d`.`id_user`=`u2`.`id_user` ' .
                'AND `d`.`id_order`=`o`.`id_order` ' .
                'AND `d`.`id_order_driver_status` IN(1,2,3,4,5,6) ' .
                'AND `d`.`not_deleted`=1' .
            ') OR EXISTS(' .
              'SELECT 1 FROM `order_driver_select` `ds` ' .
              'WHERE `ds`.`id_user`=`u2`.`id_user` ' .
                'AND `ds`.`id_order`=`o`.`id_order`' .
            ')' .
          ') ' .
          ($context['u_role'] === 1 ? 'AND `u1`.`id_user`=:user' : ''),
        [ 'user' => $context['u_id'], 'order' => $order_id, 'contractor' => $contractor_id ],
        [ 'numeric_fields' => ['bl_client', 'bl_contractor'] ]
      );
      if (!$result) $die(400, 'Invalid chat ID.');
      if ($context['u_role'] === 1 && $result['bl_client']) $die(400, 'User is blacklisted.');
      if ($context['u_role'] === 2 && $result['bl_contractor']) $die(400, 'User is blacklisted.');
      if ($context['u_role'] === 1 && $result['bl_contractor']) $die(400, 'Partner is blacklisted.');
      if ($context['u_role'] === 2 && $result['bl_client']) $die(400, 'Partner is blacklisted.');

      // Проверка связанного сообщения
      if ($reply_to) {
        $result = $query_one(
          'SELECT 1 FROM `message` ' .
          'WHERE `id_message`=:id AND `recipient_owner`=:chatId AND `recipient_owner_type`=:rtype ' .
            'AND `id_message_type` IN(:types) AND `active_status`>0',
          [ 'id' => $reply_to, 'chatId' => $chat_id, 'rtype' => $chat_recipient_type, 'types' => $reply_valid_types ]
        );
        if (!$result) $die(400, 'Invalid reply-to message ID.');
      }

      // Загрузка файла
      if ($file) {
        $ext = substr(pathinfo($file['name'],PATHINFO_EXTENSION),0,63);
        $filename_upload = $base64url_encode(join('', array_map(function() { return chr(rand(0, 255)); }, range(0, 8)))) . ($ext ? ".$ext" : '');

        // Записать данные файла в таблицу
        // Сначала записываем атомарно, без транзакции. Позже бесхозные файлы можно будет удалить.
        $upload_data = [
          'name' => $file['name'],
          'name_upload' => $filename_upload,
          'type' => $file['type'],
          'size' => $file['size']
        ];
        $result = $query(
          'INSERT INTO `dropbox_link`(`json`) VALUES(' .
            'JSON_OBJECT(' .
              '\'name\',:name,' .
              '\'name_upload\',:name_upload,' .
              '\'type\',:type,' .
              '\'size\',:size,' .
              '\'created\',NOW(0)' .
            ')' .
          ')',
          $upload_data
        );
        if (empty($result['id'])) $die(500, 'Database insert error.');
        $upload_id = $result['id'];

        // загрузить файл на dropbox
        $response = upload_to_dropbox(file_get_contents($file['tmp_name']), $filename_upload, $upload_id);
        if (!empty($response['error'])) $die(500, $response['error']);
        $file['id'] = $upload_id;
        $file['dropbox_response'] = $response['data'];
      }

      // Теперь открываем транзакцию
      $query_transaction();
      $result = $query_one(
        'SELECT ' .
          'JSON_CONTAINS(`u1`.`json`,CAST(`u2`.`id_user` AS JSON),\'$.blackList\') AS `bl_client`,' .
          'JSON_CONTAINS(`u2`.`json`,CAST(`u1`.`id_user` AS JSON),\'$.blackList\') AS `bl_contractor` ' .
        'FROM `order` `o` ' .
        'JOIN `users` `u1` ON `u1`.`id_user`=`o`.`client` ' .
        'JOIN `users` `u2` ' .
        'WHERE `o`.`id_order`=:order ' .
          'AND `u2`.`id_user`=:contractor ' .
          'AND JSON_VALID(`u1`.`json`) ' .
          'AND JSON_VALID(`u2`.`json`) ' .
          'AND (' .
            'EXISTS(' .
              'SELECT 1 FROM `order_driver` `d` ' .
              'WHERE `d`.`id_user`=`u2`.`id_user` ' .
                'AND `d`.`id_order`=`o`.`id_order` ' .
                'AND `d`.`id_order_driver_status` IN(1,2,3,4,5,6) ' .
                'AND `d`.`not_deleted`=1' .
            ') OR EXISTS(' .
              'SELECT 1 FROM `order_driver_select` `ds` ' .
              'WHERE `ds`.`id_user`=`u2`.`id_user` ' .
                'AND `ds`.`id_order`=`o`.`id_order`' .
            ')' .
          ') ' .
          ($context['u_role'] === 1 ? 'AND `u1`.`id_user`=:user ' : '') .
        'FOR SHARE',
        [ 'user' => $context['u_id'], 'order' => $order_id, 'contractor' => $contractor_id ],
        [ 'numeric_fields' => ['bl_client', 'bl_contractor'] ]
      );
      if (!$result) $die(400, 'Invalid chat ID.');
      if ($context['u_role'] === 1 && $result['bl_client']) $die(400, 'User is blacklisted.');
      if ($context['u_role'] === 2 && $result['bl_contractor']) $die(400, 'User is blacklisted.');
      if ($context['u_role'] === 1 && $result['bl_contractor']) $die(400, 'Partner is blacklisted.');
      if ($context['u_role'] === 2 && $result['bl_client']) $die(400, 'Partner is blacklisted.');
      if ($reply_to) {
        $result = $query(
          'SELECT 1 FROM `message` ' .
          'WHERE `id_message`=:replyTo AND `recipient_owner`=:chatId AND `recipient_owner_type`=:rtype ' .
            'AND `id_message_type` IN(:mtypes) AND active_status>0 ' .
          'FOR SHARE',
          [ 'chatId' => $chat_id, 'replyTo' => $reply_to, 'rtype' => $chat_recipient_type, 'mtypes' => $reply_valid_types ]
        );
        if (!$result) $die(400, 'Invalid reply-to message ID.');
      }
      $ret = $query(
        'INSERT INTO `message`(' .
          '`sender_owner`,' .
          '`sender_owner_type`,' .
          '`recipient_owner`,' .
          '`recipient_owner_type`,' .
          '`name`,' .
          '`value`,' .
          '`last_edit_datetime`,' .
          '`create_datetime`,' .
          '`create_user`,' .
          '`id_message_type`,' .
          '`id_message_upper`' .
        ') VALUES(' .
          ':user,' .                         // sender_owner
          '1,' .                             // sender_owner_type
          ':chatId,' .                       // recipient_owner
          ':rtype,' .                        // recipient_owner_type
          '\'\',' .                          // name
          (                                  // value
            $mtype === $message_regular ? ':text' :(
            $mtype === $message_audio ? 'JSON_OBJECT(\'audio\',:fileId)' :
            'JSON_OBJECT(\'caption\',:text,\'file\',:fileId)'
          )) . ',' .
          '0,' .                             // last_edit_datetime
          'NOW(0),' .                        // create_datetime
          ':user,' .                         // create_user
          ':type,' .                         // id_message_type
          ':replyTo' .                       // id_message_upper
        ')',
        [
          'user' => $context['u_id'], 'chatId' => $chat_id, 'type' => $mtype, 'text' => $text, 'replyTo' => $reply_to,
          'fileId' => $file ? $file['id'] : null, 'rtype' => $chat_recipient_type
        ]
      );
      if (empty($ret['id'])) $die(500, 'Database insert error.');
      if ($file) {
        $result = $query(
          'UPDATE `dropbox_link` ' .
          'SET `private`=0,`json`=JSON_SET(' .
            '`json`,' .
            '\'$.response\',CAST(:response AS JSON),' .
            '\'$.messageId\',:message' .
          ') WHERE `id_dropbox_link`=:id',
          [ 'id' => $file['id'], 'response' => $file['dropbox_response'], 'message' => $ret['id'] ]
        );
        if (empty($result['rows'])) $die(500, 'Database error.');
        $result = $query(
          'INSERT INTO `users_dropbox_link`(`id_user`,`id_dropbox_link`) VALUES(:user,:id)',
          [ 'user' => $context['u_id'], 'id' => $file['id'] ]
        );
        if (empty($result['rows'])) $die(500, 'Database error.');
      }
      $query_commit();

      return $ret;

    // Редактировать сообщение
    case 'editMessage':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      // очистка исходных данных
      $message_id = isset($data['id']) ? trim(strval($data['id'])) : '';
      if ($message_id <= 0) $die(400, 'Message ID not set.');
      $text = isset($data['text']) ? trim(strval($data['text'])) : '';
      $valid_types = [ $message_regular, $message_file ];

      $query_transaction();
      $result = $query_one(
        'SELECT ' .
            '`m`.`create_datetime`>NOW()-INTERVAL 25 HOUR ' .
            'AND JSON_CONTAINS(`u1`.`json`,CAST(`u2`.`id_user` AS JSON),\'$.blackList\') IS NOT TRUE ' .
            'AND JSON_CONTAINS(`u2`.`json`,CAST(`u1`.`id_user` AS JSON),\'$.blackList\') IS NOT TRUE ' .
          'AS `editable`,`m`.`id_message_type` ' .
        'FROM `message` `m`' .
        'JOIN `order` `o` ON `o`.`id_order`=SUBSTRING_INDEX(`m`.`recipient_owner`,\':\',1) ' .
        'JOIN `users` `u1` ON `u1`.`id_user`=`o`.`client` ' .
        'JOIN `users` `u2` ON `u2`.`id_user`=SUBSTRING_INDEX(`m`.`recipient_owner`,\':\',-1) ' .
        'WHERE `m`.`id_message`=:message ' .
          'AND `m`.`active_status`>0 ' .
          'AND `m`.`sender_owner_type`=1 ' .
          'AND `m`.`recipient_owner_type`=:rtype ' .
          'AND `m`.`id_message_type` IN(:mtypes) ' .
          'AND JSON_VALID(`u1`.`json`) ' .
          'AND JSON_VALID(`u2`.`json`) ' .
          'AND ' . ($context['u_role'] === 2 ? '`m`.`sender_owner`=`u2`.`id_user` ' : '`m`.`sender_owner`=`u1`.`id_user` ') .
          'AND ' . ($context['u_role'] === 2 ? '`u2`.`id_user`=:user ' : '`u1`.`id_user`=:user ') .
        'FOR SHARE OF `o`,`u1`,`u2` FOR UPDATE OF `m`',
        [ 'message' => $message_id, 'user' => $context['u_id'], 'mtypes' => $valid_types, 'rtype' => $chat_recipient_type ],
        [ 'numeric_fields' => ['editable', 'id_message_type'] ]
      );
      if (!$result) $die(400, 'Invalid message ID.');
      if (!$result['editable']) $die(400, 'Message not editable.');
      $type = $result['id_message_type'];
      if ($type === $message_regular && !$text) $die(400, 'Text not set.');

      $result = $query(
        'UPDATE `message` SET ' .
          '`value`=' . ($type === $message_regular ? ':text' : 'JSON_SET(`value`,\'$.caption\',:text)') . ',' .
          '`last_edit_datetime`=NOW(0),' .
          '`last_edit_user`=:user ' .
        'WHERE `id_message`=:message',
        [ 'message' => $message_id, 'user' => $context['u_id'], 'text' => $text ]
      );
      if (!isset($result['rows'])) $die(500, 'Database error.');
      $query_commit();

      return $result;

    // Удалить сообщение
    case 'deleteMessage':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      // очистка исходных данных
      $message_id = isset($data['id']) ? trim(strval($data['id'])) : '';
      if ($message_id <= 0) $die(400, 'Message ID not set.');
      $valid_types = [ $message_regular, $message_audio, $message_file ];

      $query_transaction();
      $result = $query_one(
        'SELECT ' .
            '`m`.`create_datetime`>NOW()-INTERVAL 25 HOUR ' .
            'AND JSON_CONTAINS(`u1`.`json`,CAST(`u2`.`id_user` AS JSON),\'$.blackList\') IS NOT TRUE ' .
            'AND JSON_CONTAINS(`u2`.`json`,CAST(`u1`.`id_user` AS JSON),\'$.blackList\') IS NOT TRUE ' .
          'AS `deletable`,' .
          'CASE WHEN `m`.`id_message_type`=:audio THEN JSON_VALUE(`value`,\'$.audio\') ' .
            'WHEN `m`.`id_message_type`=:file THEN JSON_VALUE(`value`,\'$.file\') ' .
            'ELSE NULL END AS `file_id` ' .
        'FROM `message` `m`' .
        'JOIN `order` `o` ON `o`.`id_order`=SUBSTRING_INDEX(`m`.`recipient_owner`,\':\',1) ' .
        'JOIN `users` `u1` ON `u1`.`id_user`=`o`.`client` ' .
        'JOIN `users` `u2` ON `u2`.`id_user`=SUBSTRING_INDEX(`m`.`recipient_owner`,\':\',-1) ' .
        'WHERE `m`.`id_message`=:message ' .
          'AND `m`.`active_status`>0 ' .
          'AND `m`.`sender_owner_type`=1 ' .
          'AND `m`.`recipient_owner_type`=:rtype ' .
          'AND `m`.`id_message_type` IN(:mtypes) ' .
          'AND JSON_VALID(`u1`.`json`) ' .
          'AND JSON_VALID(`u2`.`json`) ' .
          'AND ' . ($context['u_role'] === 2 ? '`m`.`sender_owner`=`u2`.`id_user` ' : '`m`.`sender_owner`=`u1`.`id_user` ') .
          'AND ' . ($context['u_role'] === 2 ? '`u2`.`id_user`=:user ' : '`u1`.`id_user`=:user ') .
        'FOR SHARE OF `o`,`u1`,`u2` FOR UPDATE OF `m`',
        [ 'message' => $message_id, 'user' => $context['u_id'], 'audio' => $message_audio, 'file' => $message_file, 'mtypes' => $valid_types, 'rtype' => $chat_recipient_type ],
        [ 'numeric_fields' => ['deletable', 'file_id'] ]
      );
      if (!$result) $die(400, 'Invalid message ID.');
      if (!$result['deletable']) $die(400, 'Message not deletable.');
      if ($result['file_id']) {
        $file_id = $result['file_id'];
        // Не удаляем файлы из Dropbox - это сделает сборщик мусора
        $result = $query(
          'UPDATE `dropbox_link` `l` ' .
          'JOIN `users_dropbox_link` `u` ON `u`.`id_dropbox_link`=`l`.`id_dropbox_link` ' .
          'SET `l`.`json`=JSON_REMOVE(`l`.`json`,\'$.messageId\'),`private`=1 ' .
          'WHERE `l`.`id_dropbox_link`=:file AND `l`.`deleted`=0 AND JSON_VALUE(`l`.`json`,\'$.messageId\')=:message ' .
            'AND `u`.`id_user`=:user AND `u`.`owner`=1 ',
          [ 'file' => $file_id,'user' => $context['u_id'], 'message' => $message_id ]
        );
        if (empty($result['rows'])) $die(500, 'Database error.');
      }

      $result = $query(
        'UPDATE `message` SET `last_edit_datetime`=NOW(0),`last_edit_user`=:user,`active_status`=0 WHERE `id_message`=:message',
        [ 'message' => $message_id, 'user' => $context['u_id'] ]
      );
      if (empty($result['rows'])) $die(500, 'Database error.');
      $query_commit();

      return $result;

    // Открыть/закрыть чат
    case 'chatOpenClose':
      $sql = 'UPDATE `order` `o` ' .
                'LEFT JOIN `order_driver` `d` ' .
                  'ON `d`.`id_order`=`o`.`id_order` ' .
                  'AND `d`.`id_user`=SUBSTRING_INDEX(:id,\':\',-1) ' .
                  'AND `d`.`id_order_driver_status` IN(1,2,3,4,5,6) ' .
                  'AND `d`.`not_deleted`=1 ' .
                'LEFT JOIN `order_driver_select` `ds` ' .
                  'ON `ds`.`id_order`=`o`.`id_order` ' .
                  'AND `ds`.`id_user`=SUBSTRING_INDEX(:id,\':\',-1) ' .
                'SET ' .
                  ($context['u_role'] === 2 ?
                    '`d`.`options`=IFNULL(' .
                      'JSON_MERGE_PATCH(`d`.`options`,JSON_OBJECT(\'chatOpen\',:open>0)),' .
                      '`d`.`options`' .
                    '),' .
                    '`ds`.`order_select_type`=IF(:open>0,\'Active\',\'Processing\') '
                  :
                    '`o`.`options`=IFNULL(' .
                      'CASE ' .
                        'WHEN :open>0 AND JSON_CONTAINS(`o`.`options`,CAST(IFNULL(`d`.`id_user`,`ds`.`id_user`) AS JSON),\'$.chatOpen\') IS NOT TRUE THEN ' .
                          'JSON_MERGE_PRESERVE(`o`.`options`,JSON_OBJECT(\'chatOpen\',JSON_ARRAY(IFNULL(`d`.`id_user`,`ds`.`id_user`)))) ' .
                        'WHEN :open=0 AND JSON_CONTAINS(`o`.`options`,CAST(IFNULL(`d`.`id_user`,`ds`.`id_user`) AS JSON),\'$.chatOpen\') THEN ' .
                          'JSON_REMOVE(`o`.`options`,' .
                            'CONCAT(' .
                              '\'$.chatOpen[\',' .
                              'FIND_IN_SET(IFNULL(`d`.`id_user`,`ds`.`id_user`),REGEXP_REPLACE(`o`.`options`->\'$.chatOpen\',\'[\\\\[\\\\]\\\\s]\',\'\'))-1,' .
                              '\']\'' .
                            ')' .
                          ') ' .
                        'ELSE `o`.`options` ' .
                      'END,' .
                      '`o`.`options`' .
                    ') '
                  ) .
                'WHERE `o`.`id_order`=SUBSTRING_INDEX(:id,\':\',1) ' .
                  'AND `o`.`id_order_status` IN(1,2,3,4,5,6) ' .
                  'AND (`d`.`id_user` IS NOT NULL OR `ds`.`id_user` IS NOT NULL) ' .
                  'AND ' .
                    ($context['u_role'] === 2 ?
                      '(`d`.`id_user`=:u_id OR `ds`.`id_user`=:u_id)'
                    :
                      '`o`.`client`=:u_id'
                    );
      return $query($sql, $data);

    // ================================================
    //                Кошельки и платежи
    // ================================================

    // Получить баланс счёта пользователя
    case 'getUserBalance':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      $result = $query_one(
        'SELECT `sum`,`reserved`,`id_currency_account_status` ' .
        'FROM `currency_account` ' .
        'WHERE `id_user`=:user AND `currency`=:currency ' .
        'ORDER BY `id_currency_account` LIMIT 1',
        [ 'user' => $context['u_id'], 'currency' => $currency ],
        [ 'numeric_fields' => ['sum', 'reserved', 'id_currency_account_status'] ]
      );
      if ($result && $result['id_currency_account_status'] === $account_status_active) {
        return ['sum' => $result['sum'], 'reserved' => $result['reserved']];
      }
      else return ['sum' => 0, 'reserved' => 0];

    // Создать платёж и вернуть confirmation_token для виджета ЮКасса
    case 'createYookassaPayment':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');

      $amount = isset($data['amount']) ? round($data['amount'], 2) : 0;
      if ($amount <= 0) $die(400, 'Invalid amount.');

      // Блокировка нужна, чтобы не создать баланс пользователя дважды
      $result = $query_one(
        'SELECT GET_LOCK(:lock,5) `lock`',
        [ 'lock' => "{$account_lock_name}_{$context['u_id']}" ],
        [ 'numeric_fields' => ['lock'] ]
      );
      if (!$result) $die(500, 'Database lock error.');

      $result = $query_one(
        'SELECT `id_currency_account` AS `id`,`id_currency_account_status` AS `status` ' .
        'FROM `currency_account` ' .
        'WHERE `id_user`=:user AND `currency`=:currency ' .
        'ORDER BY `id_currency_account` LIMIT 1',
        [ 'user' => $context['u_id'], 'currency' => $currency ],
        [ 'numeric_fields' => ['id', 'status'] ]
      );
      if (!$result) {
        $result = $query(
          'INSERT INTO `currency_account`(`id_user`,`sum`,`reserved`,`currency`,`json`,`id_currency_account_status`,`create_user`,`create_int_timestamp`) ' .
          'VALUES(:user,0,0,:currency,\'{}\',:status,:user,UNIX_TIMESTAMP())',
          [ 'user' => $context['u_id'], 'currency' => $currency, 'status' => $account_status_active ]
        );
        if (empty($result['id'])) $die(500, 'Database insert error.');
        $account_id = $result['id'];
      } else {
        if ($result['status'] !== $account_status_active) $die(400, 'Wrong account status.');
        $account_id = $result['id'];
      }

      // Снимаем блокировку после получения аккаунта
      try {
        // Даже если здесь будет сбой, при закрытии соединения блокировка всё равно снимется.
        $query('DO RELEASE_LOCK(:lock)', [ 'lock' => "{$account_lock_name}_{$context['u_id']}" ]);
      }
      catch (Exception $e) {}

      $commission = !empty(taxi::$data['site_constants']['commission_deposit']['value']) ? taxi::$data['site_constants']['commission_deposit']['value'] : 0;
      $credited_amount = round($amount * (1 - $commission / 100), 2);
      $t_key = uniqid();

      // Для одиночной вставки транзакция не нужна
      $result = $query(
        'INSERT INTO `transaction`' .
        '(`to`,`sum`,`currency`,`commission`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,`create_user`,`create_int_timestamp`) ' .
        'VALUES(:to,:amount,:currency,:commission,:credited,:json,:status,:type,:user,UNIX_TIMESTAMP())',
        [
          'to' => $account_id, 'amount' => $amount, 'currency' => $currency, 'commission' => $commission,
          'credited' => $credited_amount,
          'json' => ['id_payment_service' => $payment_service_yookassa, 'id_outer' => null, 'key' => $t_key, 'log' => []],
          'status' => $transaction_status_pending, 'type' => $transaction_type_deposit, 'user' => $context['u_id']
        ]
      );
      if (empty($result['id'])) $die(500, 'Database insert error.');
      $t_id = $result['id'];

      // ---- Создание платежа в ЮКасса ----
      try {
        $payload = [
          'amount' => [
            'value'    => number_format($amount, 2, '.', ''),
            'currency' => $currency,
          ],
          'confirmation' => [
            'type'       => 'embedded',
          ],
          'capture'    => true,
          'description' => "Пополнение счёта № $t_id",
          'merchant_customer_id' => $context['u_id'],
          'metadata' => [
            'transaction' => $t_id
          ]
        ];

        $idempotence = "{$t_key}_$t_id";

        $result = $yookassa_call('POST', 'payments', $payload, $idempotence);
        $response = $result['raw'];
        $decoded = $result['decoded'];

        if (!empty($result['error'])) {
          throw new Exception("YooKassa error: $result[error].", 502);
        }

        if (
          empty($decoded['id']) ||
          empty($decoded['confirmation']['confirmation_token']) ||
          empty($decoded['status']) || $decoded['status'] !== 'pending' ||
          empty($decoded['amount']['value']) || (float)$decoded['amount']['value'] !== $amount ||
          empty($decoded['amount']['currency']) || $decoded['amount']['currency'] !== $currency
        ) {
          throw new Exception('YooKassa error: bad response.', 502);
        }

        if (empty($decoded['metadata']['transaction']) || intval($decoded['metadata']['transaction']) !== $t_id) {
          throw new Exception('YooKassa error: bad metadata.', 502);
        }
      } catch (Exception $e) {
        $msg = $e->getMessage();
        $query(
          'UPDATE `transaction` SET ' .
            '`id_transaction_status`=:failed,`json`=JSON_MERGE_PRESERVE(`json`,' .
            (isset($decoded) && is_array($decoded)
              ? 'JSON_OBJECT(\'log\',JSON_ARRAY(JSON_OBJECT(' .
                  '\'timestamp\',DATE_FORMAT(UTC_TIMESTAMP(),\'%Y-%m-%dT%H:%i:%sZ\'),' .
                  '\'response\',CAST(:response AS JSON),' .
                  '\'error\',:error' .
                ')))'
              : 'JSON_OBJECT(\'error\',:error)'
            ) .
            '),`last_edit_user`=NULL,`last_edit_int_timestamp`=UNIX_TIMESTAMP() ' .
          'WHERE `id_transaction`=:id',
          [ 'failed' => $transaction_status_failed, 'response' => isset($response) ? $response : '', 'error' => $msg, 'id' => $t_id ]
        );
        // Результат записи в БД не проверяем, возвращаем в любом случае предыдущую ошибку
        $die($e->getCode(), $msg);
      }
      $confirmation_token = $decoded['confirmation']['confirmation_token'];

      // ---- Сохранение данных платежа в транзакции ----
      $result = $query(
        'UPDATE `transaction` SET ' .
          '`json`=JSON_SET(JSON_MERGE_PRESERVE(`json`,JSON_OBJECT(' .
            '\'log\',JSON_ARRAY(JSON_OBJECT(' .
              '\'timestamp\',DATE_FORMAT(UTC_TIMESTAMP(),\'%Y-%m-%dT%H:%i:%sZ\'),' .
              '\'response\',CAST(:response AS JSON)' .
            '))' .
          ')),\'$.id_outer\',:outerId),' .
          '`last_edit_user`=NULL,`last_edit_int_timestamp`=UNIX_TIMESTAMP() ' .
        'WHERE `id_transaction`=:id',
        [ 'response' => $response, 'outerId' => $decoded['id'], 'id' => $t_id ]
      );
      if (empty($result['rows'])) $die(500, 'Database error.');

      return [
        'transaction' => $t_id,
        'yookassaToken' => $confirmation_token,
      ];

    // Создать выплату ЮКасса
    case 'createYookassaPayout':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');

      $amount = isset($data['amount']) ? round($data['amount'], 2) : 0;
      if ($amount <= 0) $die(400, 'Invalid amount.');
      $card_id = isset($data['token']) ? trim(strval($data['token'])) : '';
      $card_num = isset($data['cardNumber']) ? trim(strval($data['cardNumber'])) : '';
      $card_type = isset($data['cardType']) ? trim(strval($data['cardType'])) : '';

      $query_transaction();
      $result = $query_one(
        'SELECT `id_currency_account` AS `id`,`sum`,`id_currency_account_status` AS `status` ' .
        'FROM `currency_account` ' .
        'WHERE `id_user`=:user AND `currency`=:currency ' .
        'ORDER BY `id_currency_account` LIMIT 1 FOR UPDATE',
        [ 'user' => $context['u_id'], 'currency' => $currency ],
        [ 'numeric_fields' => ['id', 'sum', 'status'] ]
      );
      if (!$result) $die(400, 'Account not found.');
      if ($result['status'] !== $account_status_active) $die(400, 'Wrong account status.');
      if ($result['sum'] < $amount) $die(400, 'Insufficient funds.');
      $account_id = $result['id'];

      $commission = !empty(taxi::$data['site_constants']['commission_withdraw']['value']) ? taxi::$data['site_constants']['commission_withdraw']['value'] : 0;
      $net_amount = round($amount * (1 - $commission / 100), 2);
      $t_key = uniqid();

      $result = $query(
        'INSERT INTO `transaction`' .
        '(`from`,`sum`,`currency`,`commission`,`total_sum`,`json`,`id_transaction_status`,`id_transaction_type`,`create_user`,`create_int_timestamp`) ' .
        'VALUES(:from,:amount,:currency,:commission,:net,:json,:status,:type,:user,UNIX_TIMESTAMP())',
        [
          'from' => $account_id, 'amount' => $amount, 'currency' => $currency, 'commission' => $commission, 'net' => $net_amount,
          'json' => [
            'id_payment_service' => $payment_service_yookassa,
            'card_id' => $card_id,
            'card_num' => $card_num,
            'card_type' => $card_type,
            'id_outer' => null,
            'key' => $t_key,
            'log' => []
          ],
          'status' => $transaction_status_pending, 'type' => $transaction_type_withdraw, 'user' => $context['u_id']
        ]
      );
      if (empty($result['id'])) $die(500, 'Database insert error.');
      $t_id = $result['id'];

      $result = $query(
        'UPDATE `currency_account` SET `sum`=`sum`-:amount,`reserved`=`reserved`+:amount,`last_edit_user`=:user,' .
          '`last_edit_int_timestamp`=UNIX_TIMESTAMP() ' .
        'WHERE `id_currency_account`=:id',
        [ 'id' => $account_id, 'amount' => $amount, 'user' => $context['u_id'] ]
      );
      if (empty($result['rows'])) $die(500, 'Database error.');
      // закрываем транзакцию, чтобы не блокировать таблицы на время запроса
      $query_commit();

      // ---- Создание выплаты в ЮКасса ----
      $payload = [
        'amount' => [
          'value' => number_format($net_amount, 2, '.', ''),
          'currency' => $currency
        ],
        'payout_token' => $card_id,
        'description' => "Вывод средств № $t_id",
        'metadata' => [
          'transaction' => $t_id
        ]
      ];

      $idempotence = "{$t_key}_$t_id";

      $result = $yookassa_call('POST', 'payouts', $payload, $idempotence);
      $response = $result['raw'];
      $decoded = $result['decoded'];

      if (empty($result['error'])) {
        $error = '';
        $outer_id = !empty($decoded['id']) ? $decoded['id'] : '';
        $status = 0;
        if (!empty($decoded['status'])) {
          if ($decoded['status'] === 'pending') $status = $transaction_status_pending;
          elseif ($decoded['status'] === 'succeeded') $status = $transaction_status_completed;
          elseif ($decoded['status'] === 'canceled') $status = $transaction_status_failed;
        }
        if (!$status) {
          $error = 'Unknown status';
          $status = $transaction_status_pending;
        }
      }
      else {
        $error = $result['error'];
        $status = $transaction_status_failed;
        $outer_id = null;
      }
      $yookassa_dispatch_payout($t_id, $outer_id, $status, $response, $decoded, $error);

      return [ 'transaction' => $t_id, 'status' => $status ];

    case 'getTransactions':
      if ($context['u_id'] <= 0) $die(403, 'Unauthorized.');
      $from = isset($data['from']) ? strtotime(strval($data['from'])) : '';
      if (!$from) {
        $from = strtotime('-1 month +1 day midnight');
        $this_month = strtotime('first day of today');
        if ($from > $this_month) $from = $this_month;
      }
      $to = isset($data['to']) ? strtotime(strval($data['to'])) : '';
      if (!$to) $to = strtotime('+1 day midnight');
      $type = isset($data['type']) ? trim(strval($data['type'])) : 'all';
      $t_types = [
        'all' => [
          $transaction_type_deposit,
          $transaction_type_withdraw,
          $transaction_type_reserve,
          $transaction_type_unreserve,
          $transaction_type_payment,
          $transaction_type_commission,
          $transaction_type_refund
        ],
        'topup' => [ $transaction_type_deposit ],
        'withdrawal' => [ $transaction_type_withdraw ],
        'payment' => [ $transaction_type_reserve, $transaction_type_unreserve ],
        'revenue' => [ $transaction_type_payment ],
        'commission' => [ $transaction_type_commission, $transaction_type_refund ]
      ];
      if (!isset($t_types[$type])) $die(400, 'Invalid transaction type.');
      $index = isset($data['index']) ? intval($data['index']) : 0;
      if ($index < 0) $die(400, 'Invalid starting index.');
      $limit = isset($data['limit']) ? intval($data['limit']) : 25;
      if ($limit <= 0) $die(400, 'Invalid records limit.');

      $account_id = $query_one(
        'SELECT `id_currency_account` AS `id` ' .
        'FROM `currency_account` ' .
        'WHERE `id_user`=:user AND `currency`=:currency ' .
        'ORDER BY `id_currency_account` LIMIT 1',
        [ 'user' => $context['u_id'], 'currency' => $currency ],
        [ 'numeric_fields' => ['id'] ]
      );
      if (!$account_id) return [ 'count' => 0, 'transactions' => [] ];

      $count = $query_one(
        'SELECT COUNT(1) `count` FROM `transaction` ' .
        'WHERE (`from`=:account OR `to`=:account) ' .
          'AND `id_transaction_type` IN(:types) ' .
          'AND `create_int_timestamp` BETWEEN :fromTime AND :toTime',
        [
          'account' => $account_id, 'types' => $t_types[$type], 'fromTime' => $from,
          'toTime' => $to, 'index' => $index, 'limit' => $limit
        ],
        [ 'numeric_fields' => ['count'] ]
      );
      if (!isset($count)) $die(500, 'Database error.');

      $transactions = [];
      if ($count > 0 && $index < $count) {
        $result = $query(
          'SELECT ' .
            '`id_transaction` `id`,' .
            '`sum`,' .
            '`total_sum`,' .
            '`id_transaction_status` `status`,' .
            '`id_transaction_type` `type`,' .
            'DATE_FORMAT(TIMESTAMPADD(SECOND,`create_int_timestamp`,\'1970-01-01\'),\'%Y-%m-%dT%H:%i:%sZ\') `created_at` ' .
          'FROM `transaction` ' .
          'WHERE (`from`=:account OR `to`=:account) ' .
            'AND `id_transaction_type` IN(:types) ' .
            'AND `create_int_timestamp` BETWEEN :fromTime AND :toTime ' .
          'ORDER BY `create_int_timestamp` DESC ' .
          'LIMIT :index,:limit',
          [
            'account' => $account_id, 'types' => $t_types[$type], 'fromTime' => $from,
            'toTime' => $to, 'index' => $index, 'limit' => $limit
          ],
          [ 'numeric_fields' => ['id', 'sum', 'total_sum', 'status', 'type'] ]
        );
        foreach ($result as $tr) {
          $row = [
            'id' => $tr['id'],
            'type' => $tr['type'],
            'status' => $tr['status'],
            'time' => $tr['created_at'],
            'commission' => $tr['sum'] - $tr['total_sum']
          ];
          if (
            $tr['type'] === $transaction_type_withdraw ||
            $tr['type'] === $transaction_type_reserve ||
            $tr['type'] === $transaction_type_commission
          ) {
            $row['inflow'] = 0;
            $row['outflow'] = $tr['sum'];
          }
          else {
            $row['inflow'] = $tr['total_sum'];
            $row['outflow'] = 0;
          }
          $transactions[] = $row;
        }
      }

      return [ 'count' => $count, 'transactions' => $transactions ];

    // ===============================================
    //                  Статьи и комментарии
    // ===============================================

    // Список статей
    case 'getArticles':
      $avatar_base = "https://$_SERVER[HTTP_HOST]" . FILE_PATH;
      $result = $query(
        'SELECT ' .
          '`p`.`id_blog_post` AS `id`,' .
          '`p`.`id_blog_topic` AS `topic_id`,' .
          '`t`.`name` AS `topic_name`,' .
          '`p`.`name` AS `title`,' .
          'JSON_VALUE(`p`.`value`,\'$.published_at\') AS `published_at`,' .
          'JSON_VALUE(`p`.`value`,\'$.summary\') AS `excerpt`,' .
          '`p`.`value`->\'$.cover\' AS `cover`,' .
          'DATE_FORMAT(CONVERT_TZ(NULLIF(`p`.`create_datetime`,0),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `created_at`,' .
          'DATE_FORMAT(CONVERT_TZ(NULLIF(`p`.`last_edit_datetime`,0),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `updated_at`,' .
          'JSON_OBJECT(' .
            '\'id\',`u`.`id_user`,' .
            '\'name\',CONCAT_WS(\' \',NULLIF(TRIM(`u`.`name`),\'\'),NULLIF(TRIM(`u`.`middle`),\'\'),NULLIF(TRIM(`u`.`family`),\'\')),' .
            '\'avatar\',IF(`u`.`photo_link`<>\'\',CONCAT(:baseUrl,`u`.`photo_link`),\'\'),' .
            '\'role\',`u`.`id_role`' .
          ') AS `author`,' .
          '`c`.`count` AS `comments_count` ' .
        'FROM (SELECT * FROM `blog_post` WHERE JSON_VALID(`value`) LIMIT 18446744073709551615) `p` ' .
        'JOIN (SELECT `id_blog_post`,COUNT(1) `count` FROM `blog_comment` WHERE `deleted`=0 GROUP BY `id_blog_post`) `c` ' .
          'ON `c`.`id_blog_post`=`p`.`id_blog_post`' .
        'JOIN `blog_topic` `t` ON `t`.`id_blog_topic`=`p`.`id_blog_topic` ' .
        'JOIN `users` `u` ON `u`.`id_user`=`p`.`id_user` ' .
        'WHERE `p`.`value`->>\'$.format_version\'=\'1.4\' AND `p`.`value`->>\'$.status\'=\'published\' ' .
        'ORDER BY `p`.`create_datetime` DESC,`p`.`id_blog_post` DESC',
        [ 'baseUrl' => $avatar_base ],
        [
          'json_fields' => ['cover', 'author'],
          'numeric_fields' => ['id', 'topic_id', 'author_id', 'author_role', 'comments_count']
        ]
      );
      return $result;

    // Детальная страница статьи
    case 'getArticleById':
      $article_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($article_id <= 0) $die(400, 'Article ID not set.');
      $avatar_base = "https://$_SERVER[HTTP_HOST]" . FILE_PATH;
      $result = $query_one(
        'SELECT ' .
          '`p`.`id_blog_post` AS `id`,' .
          '`p`.`id_blog_topic` AS `topic_id`,' .
          '`t`.`name` AS `topic_name`,' .
          '`p`.`name` AS `title`,' .
          'JSON_VALUE(`p`.`value`,\'$.published_at\') AS `published_at`,' .
          'JSON_VALUE(`p`.`value`,\'$.summary\') AS `excerpt`,' .
          '`p`.`value`->\'$.cover\' AS `cover`,' .
          '`p`.`value`->>\'$.format_version\' AS `format_version`,' .
          '`p`.`value`->>\'$.blocks\' AS `blocks`,' .
          'DATE_FORMAT(CONVERT_TZ(NULLIF(`p`.`create_datetime`,0),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `created_at`,' .
          'DATE_FORMAT(CONVERT_TZ(NULLIF(`p`.`last_edit_datetime`,0),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `updated_at`,' .
          'JSON_OBJECT(' .
            '\'id\',`u`.`id_user`,' .
            '\'name\',CONCAT_WS(\' \',NULLIF(TRIM(`u`.`name`),\'\'),NULLIF(TRIM(`u`.`middle`),\'\'),NULLIF(TRIM(`u`.`family`),\'\')),' .
            '\'avatar\',IF(`u`.`photo_link`<>\'\',CONCAT(:baseUrl,`u`.`photo_link`),\'\'),' .
            '\'role\',`u`.`id_role`' .
          ') AS `author`,' .
          '(SELECT COUNT(1) FROM `blog_comment` `c` WHERE `c`.`id_blog_post`=`p`.`id_blog_post` AND `c`.`deleted`=0) AS `comments_count` ' .
        'FROM (SELECT * FROM `blog_post` WHERE `id_blog_post`=:id AND JSON_VALID(`value`) LIMIT 1) `p` ' .
        'JOIN `blog_topic` `t` ON `t`.`id_blog_topic`=`p`.`id_blog_topic` ' .
        'JOIN `users` `u` ON `u`.`id_user`=`p`.`id_user` ' .
        'WHERE `p`.`value`->>\'$.format_version\'=\'1.4\' AND `p`.`value`->>\'$.status\'=\'published\' ',
        [ 'id' => $article_id, 'baseUrl' => $avatar_base ],
        [
          'json_fields' => ['cover', 'blocks', 'author'],
          'numeric_fields' => ['id', 'topic_id', 'author_id', 'author_role', 'comments_count']
        ]
      );
      if (!$result) $die(404, 'Article not found.');
      return $result;

    // Комментарии статьи
    case 'getArticleComments':
      $article_id = isset($data['articleId']) ? intval($data['articleId']) : 0;
      if ($article_id <= 0) $die(400, 'Article ID not set.');
      $result = $query_one(
        'SELECT 1 FROM `blog_post` `p` WHERE `p`.`id_blog_post`=:article AND `p`.`value`->>\'$.status\'=\'published\'',
        [ 'article' => $article_id ]
      );
      if (!$result) $die(404, 'Article not found.');
      $avatar_base = "https://$_SERVER[HTTP_HOST]" . FILE_PATH;
      return $query(
        'SELECT ' .
          '`c`.`id_blog_comment` AS `id`,' .
          '`c`.`id_blog_post` AS `article_id`,' .
          '`c`.`parent_id`,' .
          'IF(`c`.`deleted`=1,\'\',`c`.`value`) AS `text`,' .
          '`c`.`deleted`,' .
          'DATE_FORMAT(CONVERT_TZ(NULLIF(`c`.`create_datetime`,0),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `created_at`,' .
          'DATE_FORMAT(CONVERT_TZ(NULLIF(`c`.`last_edit_datetime`,0),@@time_zone,\'+00:00\'),\'%Y-%m-%dT%H:%i:%sZ\') AS `updated_at`,' .
          'LEAD(`c`.`id_blog_comment`) OVER(PARTITION BY `c`.`parent_id` ORDER BY `c`.`id_blog_comment` ASC) IS NULL AS `is_last`,' .
          'JSON_OBJECT(' .
            '\'id\',`u`.`id_user`,' .
            '\'name\',CONCAT_WS(\' \',NULLIF(TRIM(`u`.`name`),\'\'),NULLIF(TRIM(`u`.`middle`),\'\'),NULLIF(TRIM(`u`.`family`),\'\')),' .
            '\'avatar\',IF(`u`.`photo_link`<>\'\',CONCAT(:baseUrl,`u`.`photo_link`),\'\'),' .
            '\'role\',`u`.`id_role`' .
          ') AS `author` ' .
        'FROM `blog_comment` `c` ' .
        'JOIN `users` `u` ON `u`.`id_user`=`c`.`id_user` ' .
        'WHERE `c`.`id_blog_post`=:article ' .
        'ORDER BY `c`.`id_blog_comment` ASC',
        [ 'article' => $article_id, 'baseUrl' => $avatar_base ],
        [
          'json_fields' => ['author'],
          'numeric_fields' => ['id', 'article_id', 'parent_id', 'deleted', 'is_last']
        ]
      );

    // Добавить комментарий или ответ
    case 'addArticleComment':
      if ($context['u_id'] <= 0) $die(401, 'Unauthorized.');
      $article_id = isset($data['articleId']) ? intval($data['articleId']) : 0;
      if ($article_id <= 0) $die(400, 'Article ID not set.');
      if (isset($data['parentId'])) {
        $parent_id = intval($data['parentId']);
        if ($parent_id <= 0) $die(400, 'Invalid parent comment ID.');
      }
      else {
        $parent_id = null;
      }
      $text = isset($data['text']) ? trim(strval($data['text'])) : '';
      if ($text === '') $die(400, 'Comment text not set.');
      if (mb_strlen($text, 'UTF-8') > 2048) $die(400, 'Comment text is too long.');

      $query_transaction();

      if ($parent_id === null) {
        $result = $query_one(
          'SELECT 1 FROM `blog_post` ' .
          'WHERE `id_blog_post`=:article AND `value`->>\'$.status\'=\'published\' FOR SHARE',
          [ 'article' => $article_id ]
        );
        if (!$result) $die(404, 'Article not found.');
      }
      else {
        $result = $query_one(
          'SELECT `c`.`id_blog_post`=:article `valid`,`p`.`id_blog_post` IS NOT NULL AS `found` ' .
          'FROM `blog_comment` `c` ' .
          'LEFT JOIN `blog_post` `p` ON `p`.`id_blog_post`=:article AND `p`.`value`->>\'$.status\'=\'published\' ' .
          'WHERE `c`.`id_blog_comment`=:parent FOR SHARE',
          [ 'parent' => $parent_id, 'article' => $article_id ],
          [ 'numeric_fields' => ['valid', 'found'] ]
        );
        if (!$result) $die(400, 'Parent comment not found.');
        if (!$result['valid']) $die(400, 'Parent comment belongs to another article.');
        if (!$result['found']) $die(404, 'Article not found.');
      }

      $ret = $query(
        'INSERT INTO `blog_comment`(`id_blog_post`,`parent_id`,`id_user`,`value`,`deleted`,`create_datetime`) ' .
        'VALUES(:article,:parent,:user,:text,0,NOW(0))',
        [ 'article' => $article_id, 'parent' => $parent_id, 'user' => $context['u_id'], 'text' => $text ]
      );
      if (empty($ret['id'])) $die(500, 'Database insert error.');
      $query_commit();
      return $ret;

    // Редактировать комментарий
    case 'editArticleComment':
      if ($context['u_id'] <= 0) $die(401, 'Unauthorized.');
      $comment_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($comment_id <= 0) $die(400, 'Comment ID not set.');
      $text = isset($data['text']) ? trim(strval($data['text'])) : '';
      if ($text === '') $die(400, 'Comment text not set.');
      if (mb_strlen($text, 'UTF-8') > 2048) $die(400, 'Comment text is too long.');

      $result = $query_one(
        'SELECT `id_blog_post` AS `article_id`,`parent_id`,`id_user`,`deleted` ' .
        'FROM `blog_comment` WHERE `id_blog_comment`=:id',
        [ 'id' => $comment_id ],
        [ 'numeric_fields' => [ 'article_id', 'parent_id', 'id_user', 'deleted' ] ]
      );
      if (!$result) $die(404, 'Comment not found.');
      if ($result['id_user'] !== $context['u_id']) $die(403, 'User can only change their own comments.');
      if ($result['deleted'] !== 0) $die(400, 'Comment is deleted.');
      $article_id = $result['article_id'];
      $parent_id = $result['parent_id'];

      $query_transaction();
      if ($parent_id === null) {
        // Корневые комментарии: блокируем статью, чтобы сериализовать изменения корневой группы.
        $result = $query_one(
          'SELECT 1 FROM `blog_post` WHERE `id_blog_post`=:article AND `value`->>\'$.status\'=\'published\' FOR UPDATE',
          [ 'article' => $article_id ]
        );
        if (!$result) $die(404, 'Article not found.');
        $result = $query_one(
          'SELECT 1 FROM `blog_comment` ' .
          'WHERE `id_blog_post`=:article AND `parent_id` IS NULL AND `id_blog_comment`>:id LIMIT 1 FOR SHARE',
          [ 'article' => $article_id, 'id' => $comment_id ]
        );
      }
      else {
        // Ответы: блокируем только родительский комментарий, чтобы независимые ветки одной статьи не ждали друг друга.
        $rsult = $query_one(
          'SELECT 1 FROM `blog_comment` `c` JOIN `blog_post` `p` ' .
          'WHERE `c`.`id_blog_comment`=:parent AND `p`.`id_blog_post`=:article AND `p`.`value`->>\'$.status\'=\'published\' ' .
          'FOR UPDATE OF `c` FOR SHARE OF `p`',
          [ 'article' => $article_id, 'parent' => $parent_id ]
        );
        if (!$result) $die(404, 'Article not found.');
        $result = $query_one(
          'SELECT 1 FROM `blog_comment` WHERE `parent_id`=:parent AND `id_blog_comment`>:id LIMIT 1 FOR SHARE',
          [ 'parent' => $parent_id, 'id' => $comment_id ]
        );
      }
      if (!empty($result)) $die(400, 'Comment not editable.');

      $query(
        'UPDATE `blog_comment` SET `value`=:text,`last_edit_datetime`=NOW(0),`last_edit_user`=:user ' .
        'WHERE `id_blog_comment`=:id AND `deleted`=0',
        [ 'id' => $comment_id, 'text' => $text, 'user' => $context['u_id'] ]
      );
      $query_commit();
      return [ 'ok' => true ];

    // Удалить комментарий (мягко, чтобы сохранить ветку)
    case 'deleteArticleComment':
      if ($context['u_id'] <= 0) $die(401, 'Unauthorized.');
      $comment_id = isset($data['id']) ? intval($data['id']) : 0;
      if ($comment_id <= 0) $die(400, 'Comment ID not set.');

      $result = $query_one(
        'SELECT `id_blog_post` AS `article_id`,`parent_id`,`id_user`,`deleted` ' .
        'FROM `blog_comment` WHERE `id_blog_comment`=:id',
        [ 'id' => $comment_id ],
        [ 'numeric_fields' => [ 'article_id', 'parent_id', 'id_user', 'deleted' ] ]
      );
      if (!$result) $die(404, 'Comment not found.');
      if ($result['id_user'] !== $context['u_id']) $die(403, 'User can only delete their own comments.');
      if ($result['deleted'] !== 0) $die(400, 'Comment is deleted.');
      $article_id = $result['article_id'];
      $parent_id = $result['parent_id'];

      $query_transaction();
      if ($parent_id === null) {
        // Корневые комментарии: блокируем статью, чтобы сериализовать изменения корневой группы.
        $query(
          'SELECT 1 FROM `blog_post` WHERE `id_blog_post`=:article FOR UPDATE',
          [ 'article' => $article_id ]
        );
        $result = $query_one(
          'SELECT 1 FROM `blog_comment` ' .
          'WHERE `id_blog_post`=:article AND `parent_id` IS NULL AND `id_blog_comment`>:id LIMIT 1 FOR SHARE',
          [ 'article' => $article_id, 'id' => $comment_id ]
        );
      }
      else {
        // Ответы: блокируем только родительский комментарий, чтобы независимые ветки одной статьи не ждали друг друга.
        $query(
          'SELECT 1 FROM `blog_comment` WHERE `id_blog_comment`=:parent FOR UPDATE',
          [ 'parent' => $parent_id ]
        );
        $result = $query_one(
          'SELECT 1 FROM `blog_comment` WHERE `parent_id`=:parent AND `id_blog_comment`>:id LIMIT 1 FOR SHARE',
          [ 'parent' => $parent_id, 'id' => $comment_id ]
        );
      }
      if (!empty($result)) $die(400, 'Comment not deletable.');
      $query(
        'UPDATE `blog_comment` SET `deleted`=1,`last_edit_datetime`=NOW(0),`last_edit_user`=:user ' .
        'WHERE `id_blog_comment`=:id AND `deleted`=0',
        [ 'id' => $comment_id, 'user' => $context['u_id'] ]
      );
      $query_commit();
      return [ 'ok' => true ];

    default:
      $die(400, 'Unknown action.');
    }
  }
  catch (Exception $e) {
    $die($e->getCode(), $e->getMessage());
  }
});
