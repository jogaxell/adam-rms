<?php

/**
 * Generic Email Provider that should be extended for each provider
 */
class EmailHandler
{

  /**
   * Send an email using this provider
   * @param mixed $user The user causing the email to be sent
   * @param mixed $subject Email subject
   * @param mixed $body HTML body to send
   * @param array $attachments Files to attach (fork): each ["name" => shown file name, "path" => local file, "mime" => type]
   * @param array $bcc Addresses in blind copy (fork)
   * @return bool True if sent and logged in the DB, False otherwise
   */
  public static function sendEmail($user, $subject, $body, array $attachments = [], array $bcc = []): bool
  {
    throw new Exception("Not Implemented");
    // Actual implementations should call logEmail() after a successful email send
  }

  /**
   * Log the given email in the Database
   * @param mixed $user The user causing the email to be sent
   * @param mixed $subject Email subject
   * @param mixed $body HTML body to send
   * @return bool True if successfully logged, False otherwise
   */
  protected static function logEmail($user, $subject, $body, array $bcc = []): bool
  {
    global $DBLIB, $CONFIG, $bCMS, $CONFIGCLASS;
    $sqldata = array(
      "users_userid" => $user['userData']['users_userid'],
      "emailSent_html" => $body,
      "emailSent_subject" => $bCMS->cleanString($subject),
      "emailSent_sent" => date('Y-m-d G:i:s'),
      "emailSent_fromEmail" => $CONFIGCLASS->get('EMAILS_FROMEMAIL'),
      "emailSent_fromName" => $CONFIG['PROJECT_NAME'],
      'emailSent_toEmail' => $user["userData"]["users_email"],
      'emailSent_toName' => $user["userData"]["users_name1"] .  ' ' . $user["userData"]["users_name2"]
    );
    $emailid = $DBLIB->insert('emailSent', $sqldata);
    // Each blind copy is logged too, against the same user
    foreach ($bcc as $address) $DBLIB->insert('emailSent', array_merge($sqldata, ['emailSent_toEmail' => $address, 'emailSent_toName' => '']));
    if (!$emailid) return false;
    else return true;
  }

  /**
   * Get the domain of the given email address
   * @param string $email
   * @return string Domain
   */
  protected static function domainFromEmail(string $email): string
  {
    return
      substr($email, strpos($email, "@") + 1);
  }
}
