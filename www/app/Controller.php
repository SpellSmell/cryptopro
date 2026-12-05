<?php

namespace App;

use Slim\Psr7\Request;
use Slim\Psr7\Response;


class Controller {

    /**
     * @var mixed
     */
    private $content;

  public function certificates(Request $request, Response $response, array $args)
  {
    $CertFinder = new Certificate\Finder;
    $certificates = $CertFinder->
      fetch()->
      get();
    $data = [
      'status' => 'ok',
      'certificates' => $this->getCertsInfo($certificates)
    ];

    $response->getBody()->write(json_encode($this->utf8ize($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)), 200, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

    return $response;
  }

  public function license(Request $request, Response $response, array $args)
  {
    $command = '/opt/cprocsp/sbin/amd64/cpconfig -license -view 2>&1';
    exec($command, $output, $returnCode);

    $serial = null;
    $expiresInDays = null;
    $type = null;

    foreach ($output as $i => $line) {
      $line = trim($line);
      if (preg_match('/^Expires:\s*(\d+)\s*day/i', $line, $m)) {
        $expiresInDays = (int) $m[1];
      } elseif (preg_match('/^License type:\s*(.+?)\.?$/i', $line, $m)) {
        $type = trim($m[1]);
      } elseif (preg_match('/^License validity:/i', $line)) {
        // Серийный номер лицензии печатается следующей строкой
        $serial = isset($output[$i + 1]) ? trim($output[$i + 1]) : null;
      }
    }

    $expiresDate = null;
    if ($expiresInDays !== null) {
      $expiresDate = (new \DateTime())->modify("+{$expiresInDays} day")->format('Y-m-d');
    }

    $data = [
      'status' => $returnCode === 0 ? 'ok' : 'error',
      'serial' => $serial,
      'type' => $type,
      'expiresInDays' => $expiresInDays,
      'expiresDate' => $expiresDate,
      'raw' => implode("\n", $output),
    ];

    $response->getBody()->write(json_encode($this->utf8ize($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)), 200, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

    return $response;
  }

  private function utf8ize( $mixed ) {
      if (is_array($mixed)) {
          foreach ($mixed as $key => $value) {
              $mixed[$key] = $this->utf8ize($value);
          }
      } elseif (is_string($mixed)) {
          return $mixed;
      }
      return $mixed;
  }

  public function unsign(Request $request, Response $response, array $args)
  {
    $this->getFile($request);
    $this->checkEmptyFile();

    $sd = new \CPSignedData;
    $sd->set_ContentEncoding(ENCODE_BINARY);
    $sd->set_Content($this->content);
    // одновременно "расшифровывает"
    $sd->VerifyCades($this->content, CADES_BES, false);

    $data = [
      'status' => 'ok',
      'content' => $sd->get_Content()
    ];

    return $response->withJson($data);
  }

    /**
     * Подпись через cryptcp: detached=1 — открепленная (.sgn), иначе прикрепленная (.sig).
     *
     * pin необязателен: у контейнера без пароля его не передают совсем, иначе cryptcp
     * отвечает «wrong PIN». Если cryptcp не создал подпись, отвечаем 500 и
     * {"status":"fail","errMsg":...} с его сообщением, а не «ok» с пустым signedContent.
     */
    public function sign2(Request $request, Response $response, array $args)
    {
        $this->getFile($request);
        $this->checkEmptyFile();

        $query = $request->getQueryParams();
        $sha = (string)($query['sha'] ?? '');
        $pin = (string)($query['pin'] ?? '');
        $detached = ($query['detached'] ?? '') == 1;

        if ($sha === '') {
            return $this->fail($response, 'Не указан отпечаток сертификата (sha)', 400);
        }

        $fileName = tempnam('/tmp/', 'mess');
        file_put_contents($fileName, $this->content);
        $signedFile = $fileName . ($detached ? '.sgn' : '.sig');

        $command = '/opt/cprocsp/bin/amd64/cryptcp ' . ($detached ? '-signf' : '-sign')
            . ' -dir /tmp -cert -thumbprint ' . escapeshellarg($sha) . ' -nochain'
            . ($pin !== '' ? ' --pin ' . escapeshellarg($pin) : '')
            . ' ' . escapeshellarg($fileName) . ' 2>&1 </dev/null';
        $output = [];
        $returnCode = 0;
        exec($command, $output, $returnCode);

        $signedContent = is_file($signedFile) ? (string)file_get_contents($signedFile) : '';
        @unlink($fileName);
        @unlink($signedFile);

        exec("/usr/bin/find /tmp -wholename '*mess*' -ctime +1 -delete");

        $signedContent = str_replace(["\r", "\n"], '', $signedContent);

        if ($returnCode !== 0 || $signedContent === '') {
            return $this->fail(
                $response,
                'cryptcp не создал подпись (код ' . $returnCode . '): ' . $this->cryptcpError($output),
                500
            );
        }

        $data = [
            'status' => 'ok',
            'signedContent' => $signedContent
        ];

        $response->getBody()->write(json_encode($this->utf8ize($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)), 200, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return $response;
    }

    /**
     * Ответ об ошибке в формате остальных ошибок сервиса. Исключение тут не годится:
     * в Slim 4 обработчики из index.php не подключены, и клиент получил бы пустой ответ 500.
     */
    private function fail(Response $response, string $message, int $httpCode): Response
    {
        $response->getBody()->write(json_encode(
            ['status' => 'fail', 'errMsg' => $message, 'errCode' => $httpCode],
            JSON_UNESCAPED_UNICODE
        ));

        return $response->withStatus($httpCode)->withHeader('Content-Type', 'application/json');
    }

    /**
     * Строки ошибки из вывода cryptcp, например
     * «Error: The card cannot be accessed because the wrong PIN was presented. [ErrorCode: 0x8010006b]».
     */
    private function cryptcpError(array $output): string
    {
        $lines = array_values(array_filter(array_map('trim', $output), function ($line) {
            return preg_match('/error|0x[0-9a-f]{8}/i', $line) === 1;
        }));
        if (!$lines) {
            $lines = array_slice(array_values(array_filter(array_map('trim', $output), 'strlen')), -3);
        }

        return $lines ? implode(' ', $lines) : 'вывода нет';
    }

  public function verify(Request $request, Response $response, array $args)
  {
    $this->getFile($request);
    $this->checkEmptyFile();

    $sd = new \CPSignedData;
    $sd->set_ContentEncoding(BASE64_TO_BINARY);
    $sd->set_Content($this->content);
    // Бросает исключение
    $sd->VerifyCades($this->content, CADES_BES, false);

    $data = [
      'status' => 'ok'
    ];

    $signers = $sd->get_Signers();
    $data['signers'] = $this->getSignersInfo($signers);

    // Возможно получить все сертификаты, в том числе просто приложенные
    // $certificates = $sd->get_Certificates();
    // $data['certificates'] = $this->getCertsInfo($certificates);

    return $response->withJson($data);
  }

  ///////////////////////////////////////// PRIVATE

  private function getFile($request)
  {
    $this->content = $request->getBody()->getContents();
  }

  private function checkEmptyFile()
  {
    if(strlen($this->content) === 0)
    {
      throw new \App\Exception("Empty file", 449);
    }
  }

  private function getCertByQuery(Request $request)
  {
      $sha = $request->getQueryParams()['sha'];
      $CertFinder = new Certificate\Finder;
      $certificates = $CertFinder->
      findType('sha1')
          ->query($sha)->
          fetch()->
          get();
    return $certificates->Item(1);
  }

  private function getCertsInfo(\CPCertificates $certificates)
  {
    $ret = [];
    for($i = 1; $i <= $certificates->Count(); $i++)
    {
      $cert = $certificates->Item($i);
      $CertInfo = new Certificate\Info($cert);
      $ret[] = $CertInfo->get();
    }
    return $ret;
  }

  private function getSignersInfo(\CPSigners $signers)
  {
    $ret = [];
    for($i = 1; $i <= $signers->get_Count(); $i++)
    {
      $cert = $signers->get_Item($i)->get_Certificate();
      $CertInfo = new Certificate\Info($cert);
      $ret[] = $CertInfo->get();
    }
    return $ret;
  }
}
