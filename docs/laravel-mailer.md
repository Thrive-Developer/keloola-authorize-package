# Laravel mailer melalui API SSO

Package menyediakan transport `keloola` yang meneruskan Laravel Mailable ke API email SSO. SSO memilih SMTP dari UUID organisasi pada Mailable. Token mengenali aplikasi; token tidak memilih organisasi.

## Konfigurasi

Pasang versi package yang menyertakan `Mail/Mailable.php` dan `Mail/KeloolaTransport.php`. Service provider mendaftarkan transport dan konfigurasi `mail.mailers.keloola` secara otomatis jika belum ada. Tidak perlu menyalin kode transport ke setiap aplikasi.

```dotenv
MAIL_MAILER=keloola
KELOOLA_AUTH_SSO_HOST=https://accounts.example.com
KELOOLA_SHARED_MAIL_TOKEN=kmail_REPLACE_WITH_APPLICATION_TOKEN
```

Jika konfigurasi package pernah dipublikasikan, pastikan `config/keloolauthorize.php` memiliki:

```php
'shared_mail' => [
    'base_url' => env('KELOOLA_AUTH_SSO_HOST'),
    'token' => env('KELOOLA_SHARED_MAIL_TOKEN'),
],
```

Laravel tetap memerlukan alamat From yang valid untuk membentuk email. Identitas pengirim sebenarnya mengikuti SMTP terverifikasi organisasi di SSO; From pada Mailable tidak mengganti pengirim SSO. Simpan token pada backend saja. Setelah mengubah konfigurasi deployment, bangun ulang config cache dan restart worker sesuai proses deployment aplikasi.

Organisasi harus memiliki SMTP terverifikasi; aplikasi harus terpasang dengan subscription aktif. API memeriksanya saat submission dan sebelum pengiriman SMTP.

## Mailable aplikasi

Ganti import `Illuminate\Mail\Mailable` menjadi base class package. Pertahankan implementasi `build()`, atau `envelope()`, `content()`, dan `attachments()` aplikasi.

```php
use Illuminate\Bus\Queueable;
use Illuminate\Queue\SerializesModels;
use Keloola\KeloolaSsoAuthorize\Mail\Mailable;

class PurchaseInvoiceEmail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public $invoice) {}

    public function build()
    {
        return $this->subject('Purchase Invoice '.$this->invoice->number)
            ->view('emails.purchase-invoice');
    }
}
```

Panggil sebelum enqueue, menggunakan UUID SSO milik dokumen yang sudah diotorisasi backend. Nama relasi berikut hanya contoh:

```php
$mail = (new PurchaseInvoiceEmail($invoice))
    ->forOrganization($invoice->organization->sso_id)
    ->withMailReference('purchase-invoice-'.$invoice->id.'-v1');

Mail::to($customer->email)->cc($finance->email)->send($mail);
```

Untuk antrean, gunakan `queue($mail)` sebagai pengganti `send($mail)`. UUID dan referensi ikut tersimpan dalam payload job. Worker tidak membaca organisasi pengguna yang sedang login dan tidak menyimpan organisasi dalam state global. Panggil `forOrganization()` sebelum `queue()`, bukan baru di `build()` saat worker berjalan.

Jika tidak memberi `withMailReference()`, UUID acak dibuat saat `forOrganization()` dipanggil. Referensi tersebut stabil untuk pengulangan payload antrean yang sama. Untuk retry lintas request atau objek Mailable baru, gunakan referensi bisnis yang sama dan konten identik. Ubah versi referensi hanya untuk email bisnis baru yang memang ingin dikirim ulang. Rendering konten yang berubah saat retry akan menghasilkan konflik HTTP 409 dan perlu direkonsiliasi.

Tidak ada fallback UUID dari `.env`, default user, atau pesan sebelumnya. UUID yang hilang/tidak valid menyebabkan kegagalan. Laravel Mailable biasa dan `Mail::raw()` tidak menyediakan konteks ini; gunakan base class package untuk mailer Keloola. Laravel Notification mail channel membutuhkan adapter terpisah jika belum menghasilkan Mailable dengan konteks tersebut.

## Dukungan dan batasan

- Teks, HTML, alternatif teks pada HTML, To dan CC didukung. Display name penerima tidak diteruskan; API menggunakan alamat email.
- Maksimal 20 To, 20 CC, tiga lampiran dengan ukuran tiap lampiran maksimal 2 MiB. Jenis lampiran: PDF, CSV, teks, PNG, JPEG. Nama file mengikuti validasi API.
- BCC, Reply-To, inline attachment/CID, priority, tags, metadata dan custom headers belum didukung dan ditolak sebelum HTTP agar konten tidak hilang diam-diam.
- Metadata internal `X-Keloola-Organization` dan `X-Keloola-Reference` hanya menjadi input transport, tidak diteruskan melalui API sebagai header email. SSO membuat Message-ID sendiri.
- HTTP sukses berarti SSO menerima email ke outbox. Event Laravel `MessageSent` bukan bukti inbox delivery. Periksa status/log SSO atau gunakan `SharedMailClient::status()` / `findByReference()`.
- SDK tidak mengulang HTTP otomatis. Timeout bisa berarti submission sudah diterima; rekonsiliasi atau ulangi dengan referensi dan konten yang sama. Status `failed`/`unknown` tidak dilaporkan transport sebagai sukses.
- Jangan pasang fallback SMTP otomatis untuk transport ini. Timeout atau status tidak pasti harus direkonsiliasi agar tidak mengirim email dua kali melalui jalur berbeda.
- Mailer yang dipilih eksplisit lewat `Mail::mailer('smtp')` tidak mengikuti perubahan `MAIL_MAILER`.

## Verifikasi

`tests/KeloolaMailerTest.php` menguji default mailer, konversi konten/lampiran, serialisasi `SendQueuedMailable`, referensi saat retry, isolasi organisasi antar pesan, validasi dan penanganan kegagalan API. Pengujian memakai HTTP fake; tidak mengirim email sungguhan. Lingkungan lokal yang tersedia menggunakan Laravel 12 dan PHP 8.4; versi Laravel lain memerlukan pengujian matrix sebelum rilis.
