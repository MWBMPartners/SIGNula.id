<?php
/**
 * 🧪 Uploading a profile photo, and the address an app is given for it.
 *
 * @package SIGNula\Tests\Integration\Pages
 */

namespace SIGNula\Tests\Integration\Pages;

require_once __DIR__ . '/PageTestCase.php';
requireSource('private_html/auth/OAuthClientManager.php');

class ProfilePhotoTest extends PageTestCase
{
    public function testAnUploadedPhotoIsServedByTheAppsOwnUserId(): void
    {
        $user = $this->user();
        $this->login($user['userID']);

        $this->upload();

        $this->assertSame('upload', $this->value("SELECT avatarType FROM tblUserAvatars WHERE userID = ?", [$user['userID']]));

        $client = \OAuthClientManager::registerClient(null, 'Photo app', 'public',
            ['https://photo.example.com/cb'], ['openid', 'profile']);
        $app = $client['clientIdentifier'];
        $sub = bin2hex(random_bytes(32));
        $this->sql("INSERT INTO tblOAuthSubjects (userID, clientID, subjectHash) VALUES (?, ?, ?)",
            [$user['userID'], $client['clientID'], $sub]);
        $address = "/avatar/?app={$app}&u={$sub}&size=256";

        $photo = $this->http('GET', $address, browser: 'app');
        $this->assertSame(200, $photo['status']);
        $this->assertSame(256, getimagesizefromstring($photo['body'])[0]);
        // Somebody else's ID, or one of another app, finds nothing
        $this->assertSame(404, $this->http('GET', "/avatar/?app={$app}&u=" . str_repeat('0', 64), browser: 'app')['status']);
        $this->assertSame(404, $this->http('GET', "/avatar/?app=other&u={$sub}", browser: 'app')['status']);

        // Nothing is served once the photo is gone, and never another company's
        $this->sql("UPDATE tblUserAvatars SET avatarType = 'url', avatarURL = 'https://pictures.example.com/a.png'
            WHERE userID = ?", [$user['userID']]);
        $this->assertSame(404, $this->http('GET', $address, browser: 'app')['status']);
    }

    private function upload(): void
    {
        $image = imagecreatetruecolor(300, 300);
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        $token = $this->http('GET', '/__csrf')['body'];
        $boundary = 'b' . bin2hex(random_bytes(8));
        $body = '';
        foreach (['csrf_token' => $token, 'action' => 'upload_avatar'] as $name => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"avatar\"; filename=\"me.png\"\r\n"
            . "Content-Type: image/png\r\n\r\n{$png}\r\n--{$boundary}--\r\n";
        $this->http('POST', '/settings/profile', $body, ["Content-Type: multipart/form-data; boundary={$boundary}"]);
    }
}
