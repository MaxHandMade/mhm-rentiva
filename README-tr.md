# MHM Rentiva - WordPress Araç Kiralama Eklentisi

<div align="right">

**🌐 Dil / Language:** 
[![TR](https://img.shields.io/badge/Language-Turkce-red)](README-tr.md) 
[![EN](https://img.shields.io/badge/Language-English-blue)](README.md) 
[![Degisiklikler TR](https://img.shields.io/badge/Changelog-TR-orange)](changelog-tr.json) 
[![Changelog](https://img.shields.io/badge/Changelog-EN-green)](changelog.json)

</div>

<p align="center">
  <img src=".wordpress-org/banner-1544x500.png" alt="MHM Rentiva — WordPress için Araç Kiralama Rezervasyon Sistemi" width="800">
</p>

![Version](https://img.shields.io/badge/version-6.10.0-blue.svg)
![WordPress](https://img.shields.io/badge/WordPress-7.0%2B-blue.svg)
![PHP](https://img.shields.io/badge/PHP-8.2%2B-purple.svg)
![License](https://img.shields.io/badge/license-GPL--2.0%2B-green.svg)

**WordPress için araç kiralama yönetimi.** Filonuzu, müsaitliği, rezervasyonları ve müşterileri WordPress yönetim panelinden yönetin; ön yüzdeki ödemeleri WooCommerce alır, böylece mevcut ödeme yöntemleriniz çalışmaya devam eder. WordPress en iyi uygulamalarıyla geliştirildi, dokuz dilde çevirisiyle gelir.

Aşağıdaki **Lite** sütununda yer alan her şey eksiksiz çalışır: araç, rezervasyon veya ilan sınırı, özellik sayacı ya da kilitli ekran yoktur.

---

## 🧩 Sürümler — Lite ve Pro farkı

**Bu depo MHM Rentiva (Lite)'dır** — WordPress.org'da yayınlanan ücretsiz sürüm. Deneme sürümü değil, eksiksiz bir kiralama sistemidir: aşağıdaki **Lite** sütunundaki her şey tam çalışır; araç, rezervasyon veya ilan sınırı, özellik sayacı ya da kilitli ekran yoktur. Lite'ta hiçbir şey Pro'yu özendirmek için kısıtlanmamıştır ve Lite, yönetici panelinizde Pro reklamı yapmaz.

**MHM Rentiva Pro**, Lite'ın yanına kurulan *ayrı ücretli bir eklentidir*. Lite'ın yerini almaz — üzerine pazaryeri, transfer ve uyumluluk katmanını ekler.

| Yetenek | Lite (bu depo) | Pro eklentisi |
| --- | :---: | :---: |
| Filo ve araç yönetimi — sınırsız | ✅ | ✅ |
| Uygunluk, rezervasyon motoru ve yönetici takvimi | ✅ | ✅ |
| Fiyat takvimi — yıllık sezonlar, özel dönemler, haftanın günü çarpanları | ✅ | ✅ |
| Teslimde ödeme — personelin onayladığı kiralama talepleri, sitede ödeme alınmaz | ✅ | ✅ |
| Tek sayfada rezervasyon — tarihler, ek hizmetler, kiralama sözleşmesi ve ödeme aynı ödeme sayfasında | ✅ | ✅ |
| Çok dilli siteler (Polylang ile denendi) — bağlantılar ziyaretçinin dilindeki sayfaya gider | ✅ | ✅ |
| Kiralama belgeleri — mühürlü sözleşme, teslim ve iade kayıtları, saklama süresi | ✅ | ✅ |
| Müşteriler, rezervasyon geçmişi, müşteri CSV'si | ✅ | ✅ |
| WooCommerce ödemesi + çevrimdışı manuel rezervasyon | ✅ | ✅ |
| Düzenlenebilir şablonlarla e-posta bildirimleri | ✅ | ✅ |
| Müşteri hesap sayfaları — rezervasyonlar, favoriler, ödeme geçmişi | ✅ | ✅ |
| 16 kısa kod · 16 Gutenberg bloğu · 17 Elementor widget'ı | ✅ | ✅ |
| Değerlendirmeler, yorumlar, araç karşılaştırma, iletişim formu | ✅ | ✅ |
| REST API — uygunluk, müşteriler, kontrol paneli | ✅ | ✅ |
| **Araca özel dönem fiyatı ve döneme özel en az gün** | — | ✅ |
| **Çok bayili pazaryeri** — bayi başvurusu, bayi paneli, bayi ilanları | — | ✅ |
| **Bayi hakedişleri, komisyon ve defter (ledger)** | — | ✅ |
| **Bayi raporları ve itirazlar** | — | ✅ |
| **VIP transfer + konum bazlı rotalar** | — | ✅ |
| **Müşteri mesajlaşması** | — | ✅ |
| **Gelişmiş raporlar** | — | ✅ |
| **Ayrı dışa aktarma ekranı** | — | ✅ |
| **KVKK/GDPR ve veri saklama araçları** | — | ✅ |

Pro yetenekleri yalnızca gizlenmez, **geçerli bir lisansa bağlanır** — Pro kurulu ama lisanssızsa o yüzeyler kapalı kalır.

Pro için: **[wpalemi.com/rentiva](https://wpalemi.com/rentiva/)**. Her iki sürümün özellik bazlı tam dokümantasyonu: [dokümantasyon sitesi](https://maxhandmade.github.io/mhm-rentiva-docs/).

> Bu dosya geliştiricilere yöneliktir ve dağıtılan eklenti paketine **girmez** (`.distignore`). WordPress.org listelemesini `readme.txt` besler; o dosyada — projenin Karar A'sı gereği — karşılaştırma tablosu ve satın alma çağrısı bulunmaz.

---

## 📋 İçindekiler

- [Sürümler — Lite ve Pro farkı](#-sürümler--lite-ve-pro-farkı)
- [Genel Bakış](#-genel-bakış)
- [Temel Özellikler](#-temel-özellikler)
- [Silme Sistemi](#-silme-sistemi)
- [Kurulum](#-kurulum)
- [Yapılandırma](#-yapılandırma)
- [Kullanım Kılavuzu](#-kullanım-kılavuzu)
- [Shortcode Referansı](#-shortcode-referansı)
- [REST API Dokümantasyonu](#-rest-api-dokümantasyonu)
- [Proje Yapısı](#-proje-yapısı)
- [Gereksinimler](#-gereksinimler)
- [Geliştirme](#-geliştirme)
- [Modern React Admin Arayüzü](#-modern-react-admin-arayüzü)
- [Katkıda Bulunma](#-katkıda-bulunma)
- [Değişiklik Geçmişi](#-değişiklik-geçmişi-changelog)
- [Lisans](#-lisans)
- [Geliştirici](#-geliştirici)
- [Destek](#-destek)
- [Projeyi Yıldızlayın](#-projeyi-yıldızlayın)

---

## 🎯 Genel Bakış

MHM Rentiva, araç kiralama işletmeleri için tasarlanmış kapsamlı bir WordPress eklentisidir. Araba kiralama şirketi, bisiklet/motosiklet kiralama hizmeti veya herhangi bir araç tabanlı kiralama işletmesi yönetiyorsanız, bu eklenti operasyonlarınızı verimli bir şekilde yönetmek için ihtiyacınız olan her şeyi sağlar.

### Bu Eklenti Ne Yapar?

- **Araç Yönetimi**: Galeri, kategoriler, fiyatlandırma ve müsaitlik ile eksiksiz araç envanter yönetimi
- **Rezervasyon Sistemi**: Gerçek zamanlı müsaitlik kontrolü, rezervasyon yönetimi ve otomatik iptal
- **Fiyat Takvimi**: Yıllık sezonlar, tek seferlik özel dönemler ve haftanın günü çarpanları; bütün filo için tek ekranda
- **Kiralama Belgeleri**: Kiralama sözleşmesi, teslim ve iade kayıtları, saklama süresi; hepsi isteğe bağlı
- **Ödeme İşleme**: Tüm frontend rezervasyonları için WooCommerce entegrasyonu ile güvenli ödeme işlemleri
- **WooCommerce Hesabım Entegrasyonu**: Müşteriler standart WooCommerce "Hesabım" sayfasını kullanır; eklenti bu sayfaya Rezervasyonlarım, Favorilerim ve Ödeme Geçmişi sekmelerini ekler
- **Kontrol Paneli**: Gelir, rezervasyon, müşteri ve araç özetleri
- **E-posta Sistemi**: Özelleştirilebilir HTML şablonları ile otomatik e-posta bildirimleri
- **REST API**: Rezervasyon arayüzü için müsaitlik sorguları ve React yönetim ekranları için veri

### Bu Eklenti Kimler İçin?

- **Araba Kiralama Şirketleri**: Filo, rezervasyon ve müşteri ilişkilerini yönetin
- **Bisiklet/Motosiklet Kiralama**: Müsaitliği takip edin ve ödemeleri işleyin
- **Ekipman Kiralama İşletmeleri**: Her türlü araç veya ekipmanı kiralayın
- **Dokuz Dilde Hazır**: Türkçe, Almanca, İspanyolca, Fransızca, İtalyanca, Brezilya Portekizcesi, Felemenkçe, Lehçe ve Rusça çevirileriyle gelir (kaynak dil İngilizce); başka dillere de çevrilebilir

---

## ✨ Temel Özellikler

### 🚗 Araç Yönetim Sistemi

**Temel Araç Özellikleri:**
- **Özel Post Tipi**: Araçlar için yerel WordPress post tipi
- **Araç Galerisi**: WordPress Medya Kütüphanesi entegrasyonu ile görsel yükleme (üst sınır ayarlardan yönetilir, varsayılan 50)
- **Sürükle-Bırak Sıralama**: Sezgisel sürükle-bırak arayüzü ile araç görsellerini yeniden sıralama
- **Araç Kategorileri**: Araçları organize etmek için hiyerarşik taksonomi sistemi
- **Araç Meta Verileri**: 
  - Araç başına bir günlük fiyat; sezonlar, özel dönemler ve haftanın günleri bunu değiştirir (bkz. Fiyat Takvimi)
  - Araç özellikleri (marka, model, yıl, yakıt tipi, şanzıman, vb.)
  - Özellik ve ekipman listeleri
  - Depozito oranı (toplamın yüzdesi)
  - Müsaitlik durumu
  - Öne çıkan araç seçeneği
- **Arama ve Filtreleme**: Kategori, durum ve fiyat aralığına göre gelişmiş filtreleme
- **Araç Karşılaştırma**: Birden fazla aracı yan yana karşılaştırma

**Araç Görüntüleme Seçenekleri:**
- Grid ve liste görünümleri (`[rentiva_vehicles_grid]`, `[rentiva_vehicles_list]`)
- Öne çıkan araçlar slider/grid görünümü (`[rentiva_featured_vehicles]`)
- Tek araç detay sayfaları
- Gelişmiş filtrelerle arama sonuçları
- Müsaitlik takvimi entegrasyonu (`[rentiva_availability_calendar]`)

### 🗓️ Fiyat Takvimi

`MHM Rentiva > Fiyat takvimi`, bütün filonun fiyatını tek ekrandan yönetir (6.7.0'dan beri).

<p align="center">
  <img src="https://ps.w.org/mhm-rentiva/assets/screenshot-9.png" alt="Fiyat takvimi ekranı (İngilizce arayüz): on iki aylık ön izleme, sezonlar ve haftanın günü çarpanları" width="800">
</p>

- **Sezonlar** istediğiniz günde başlar ve biter, her yıl tekrarlanır; birbiriyle çakışamaz
- **Özel dönemlerin** (yılbaşı, bayram gibi) kendi tarihleri vardır ve o günlerde sezonun yerine geçer
- **Haftanın her günü için bir çarpan**, bütün araçlar için bir temel fiyat çarpanı
- **On iki aylık ön izleme**; "Bir güne bak" herhangi bir günün fiyatının nasıl çıktığını kaydetmeden önce gösterir
- **Bir sezondan ötekine geçen kiralama** gün gün, her gün kendi kuralıyla fiyatlanır; arama, rezervasyon formu, sepet ve sipariş aynı toplamı gösterir
- **En az ve en çok kiralama günü** rezervasyon formunda, sepette, ödemede ve personelin girdiği rezervasyonlarda geçerlidir (Ayarlar > Araç yönetimi)
- **MHM Rentiva Pro** bir dönem için araca özel çarpan ya da sabit günlük fiyat ve dönem başına en az gün ekler

Kılavuz: [Türkçe](https://maxhandmade.github.io/mhm-rentiva-docs/tr/docs/features-usage/pricing-calendar/) · [English](https://maxhandmade.github.io/mhm-rentiva-docs/docs/features-usage/pricing-calendar/) · [Español](https://maxhandmade.github.io/mhm-rentiva-docs/es/docs/features-usage/pricing-calendar/) · [Deutsch](https://maxhandmade.github.io/mhm-rentiva-docs/de/docs/features-usage/pricing-calendar/)

### 📅 Rezervasyon Sistemi

**Rezervasyon Yönetimi:**
- **Gerçek Zamanlı Müsaitlik**: Otomatik çakışma tespiti ve önleme
- **Veritabanı Kilitleme**: Satır düzeyinde kilitleme ile çift rezervasyonu önler
- **Rezervasyon Durumları**: 
  - Taslak (`draft`)
  - Ödeme Bekleniyor (`pending_payment`) — WooCommerce siparişi oluşturuldu, ödeme bekleniyor
  - Beklemede (`pending`) — Admin onayı bekleniyor
  - Onaylandı (`confirmed`) — Ödeme alındı
  - Devam Ediyor (`in_progress`) — Araç teslim edildi, kiralama sürüyor
  - Tamamlandı (`completed`) — Araç iade edildi
  - İptal Edildi (`cancelled`)
  - İade Edildi (`refunded`)
  - Gelmedi (`no_show`)
- **Otomatik İptal**: Ödenmemiş rezervasyonlar için yapılandırılabilir otomatik iptal (varsayılan: 30 dakika)
- **Manuel Rezervasyonlar**: Yönetici, doğrudan yönetim panelinden rezervasyon oluşturabilir
- **Rezervasyon Takvimi**: Admin panelinde tüm rezervasyonların aylık takvim görünümü
- **Rezervasyon Geçmişi**: Müşteriler ve admin için tam rezervasyon geçmişi

**Rezervasyon Özellikleri:**
- Doğrulamalı tarih aralığı seçimi
- Müsaitlik kontrollü araç seçimi
- Ek hizmetler entegrasyonu
- Müşteri bilgisi toplama
- Ödeme işlem entegrasyonu
- Offline ödemeler için makbuz yükleme (Manuel rezervasyonlar)
- E-posta onayları
- Rezervasyon hatırlatıcıları

### 📄 Kiralama Belgeleri

Sözleşme, ön ödeme bildirimi ve saklama süresi siz açana kadar kapalıdır (`MHM Rentiva > Ayarlar > Rezervasyon yönetimi`). Teslim ve iade kayıtlarının kutusu her rezervasyonda vardır, boş bırakabilirsiniz. Yasal yükümlülükleri yerine getirmek işletmenizin sorumluluğundadır.

- Rezervasyon belgelerinde yer alan **işletme bilgileri**
- **Kiralama sözleşmesi**: müşterinin rezervasyon formunda onayladığı metin, parmak iziyle rezervasyona mühürlenir
- Ödeme sayfasında **ön ödeme (kapora) bildirimi**: metin olarak ya da müşterinin işaretlemesi gereken kutu olarak
- **Teslim ve iade kayıtları**: yer ve saat, kilometre, yakıt ya da şarj, hasar, ekipman ve sürücüler
- **Saklama süresi**: süre dolmadan belgeli rezervasyon silinemez ve anonimleştirilemez

### 💳 Ödeme Sistemi

**1. Frontend (Müşteri) Ödemeleri (WooCommerce ile)**
- **WooCommerce Entegrasyonu**: Tüm frontend rezervasyonları WooCommerce üzerinden güvenle işlenir.
- **Ödeme Yöntemleri**: WooCommerce tarafından desteklenen tüm yöntemleri (Kredi Kartı, Banka Havalesi, PayPal, Kapıda Ödeme, vb.) kabul edin.
- **Otomatik Durum Güncellemeleri**: Rezervasyon durumları, WooCommerce sipariş durumuna göre otomatik güncellenir.

**2. Teslimde Ödeme (isteğe bağlı)**
- **Kiralama talebi**: `Ayarlar > Ödeme > Kiralama ödeme türü > Teslimde ödeme` seçilince ziyaretçi talep gönderir, sitede ödeme yapmaz. Personel talebi onaylar ya da reddeder, ödemeyi aracı teslim ederken işaretler.
- **Onay süresi**: süresinde onaylanmayan talep kendiliğinden iptal olur (varsayılan 24 saat) ve araç yeniden kiralanabilir.
- **Kendi araçlarınız**: bayi araçları ve transferler (Pro) her zamanki gibi ödenir.

**3. Manuel Ödemeler (Sadece Yönetici)**
- **Manuel Ödeme Kaydı**: Yöneticiler manuel oluşturulan rezervasyonlar için ödemeleri (Nakit/Havale) sisteme işleyebilir.
- **Makbuz Yönetimi**: Yöneticiler manuel rezervasyonlara ödeme kanıtı ekleyebilir.

**Ödeme Özellikleri:**
- Kısmi ödeme desteği — Depozito sistemi (yüzde bazlı)
- **Kalan Ödeme**: Depozito ile oluşturulan rezervasyonlarda müşteriler, Hesabım → Rezervasyon Detayı sayfasından kalan bakiyeyi ödeyebilir — aktif tüm WooCommerce ödeme altyapıları kod değişikliği gerektirmeden çalışır
- **Kalanın ödeneceği zaman** (Ayarlar → Rezervasyon → Kalan ödeme, iki seçenek de ücretsiz): **Teslimde** (varsayılan) — müşteri kalanı aracı teslim alırken öder; **Çevrimiçi, ücretsiz iptal süresi bitene kadar** — müşteri kalanı ücretsiz iptal süresi bitmeden site üzerinden öder; ödenmezse rezervasyon iptal edilir ve kapora iade edilmez. Teslime iptal süresi + 24 saatten az kaldığında kapora seçeneği sunulmaz
- Kısmi ve tam iade desteği (WooCommerce API üzerinden)
- Ödeme durumu takibi
- Güvenli işlem yönetimi

### 👥 Müşteri Yönetimi

**Müşteri Hesap Sistemi:**
- **WordPress & WooCommerce Entegrasyonu**: Standart WordPress kullanıcı sistemi ve WooCommerce `customer` rolü kullanılır
- **WooCommerce Hesabım Entegrasyonu**: Müşteriler WooCommerce'in "Hesabım" sayfasını kullanır; eklenti bu sayfaya özel sekmeler ekler
- **Hesap Sekmeleri** (WooCommerce Hesabım içinde):
  - Filtre seçenekleri ile rezervasyon geçmişi
  - Favori araçlar listesi
  - Ödeme geçmişi

**Hesap Shortcode'ları:**
- `[rentiva_user_dashboard]` - 6.2.0'da kullanımdan kaldırılmıştır; müşterileri WooCommerce Hesabım sayfasına yönlendiren bir uyarı gösterir, 7.0'da kaldırılacaktır.
- `[rentiva_my_bookings]` - Rezervasyon geçmişi
- `[rentiva_my_favorites]` - Favori araçlar
- `[rentiva_payment_history]` - Ödeme işlemleri

> **Not:** Giriş, kayıt ve hesap detayları WooCommerce'in kendi sayfaları üzerinden yönetilir.

**Müşteri Özellikleri:**
- Rezervasyon sırasında otomatik hesap oluşturma
- Şifre sıfırlama işlevi
- Rezervasyon bildirimleri
- E-posta bildirimleri

### 📊 Raporlama ve Analitik

**MHM Rentiva > Başlangıç ekranı** (React ekranı):

- **Gelir**: Toplam ve aylık gelir, yalnız tamamlanan ve onaylanan rezervasyonlardan
- **Rezervasyonlar**: Toplamlar, durum dağılımı ve son rezervasyonlar
- **Araçlar ve müşteriler**: Filo ve müşteri özetleri
- **Kapora ve ödemeler**: Bekleyen ödemeler ve kalan tutarlar

Tarih aralıklı rapor ekranı MHM Rentiva Pro'dadır.

### 📧 E-posta Bildirim Sistemi

**1. Rezervasyon E-postaları:**
- Yeni rezervasyon oluşturuldu (müşteriye)
- Yeni rezervasyon oluşturuldu (admin bildirimi)
- Rezervasyon durumu değişti (müşteriye)
- Ödeme süresi doldu — otomatik iptal bildirimi
- Manuel iptal bildirimi (müşteriye)
- Teslim hatırlatıcısı (pickup reminder)
- Hoşgeldin e-postası (ilk rezervasyon sonrası)

**2. İade E-postaları:**
- İade işlendi bildirimi (`RefundNotifications`)

> **Not:** Hesap oluşturma, şifre sıfırlama gibi hesap e-postaları WooCommerce tarafından yönetilir.

**E-posta Özellikleri:**
- **Özelleştirilebilir**: Admin ayarlarından her şablonun konu ve içeriği değiştirilebilir
- **HTML Şablonlar**: Dinamik placeholder desteği (`{booking_id}`, `{vehicle_title}`, vb.)
- **E-posta Loglama**: Hata ayıklama için tüm e-postalar `EmailLog` post tipiyle loglanır
- **Şablon Sistemi**: Merkezi `Mailer::send()` üzerinden standart gönderim

### 🌍 Uluslararasılaştırma ve Yerelleştirme

**Dil Desteği:**
- **Paketli çeviriler**: Türkçe (`tr_TR`), Almanca (`de_DE`), İspanyolca (`es_ES`), Fransızca (`fr_FR`), İtalyanca (`it_IT`), Brezilya Portekizcesi (`pt_BR`), Felemenkçe (`nl_NL`), Lehçe (`pl_PL`) ve Rusça (`ru_RU`) `languages/` içinde gelir, her dize çevrilidir. Kaynak dil İngilizcedir; başka bir dil `.po` dosyasıyla ya da translate.wordpress.org üzerinden eklenebilir.
- **57 Locale**: `LanguageHelper` tarih, sayı ve yazı biçimi için 57 WordPress locale'ini tanır (`en_US`, `tr_TR`, `de_DE`, `ar` vb.) — bu biçim desteğidir, çeviri değil.
- **Merkezi Yönetim**: `LanguageHelper` sınıfı ile birleşik locale yönetimi
- **Otomatik Algılama**: WordPress `get_locale()` fonksiyonunu kullanır
- **JavaScript Locale Dönüşümü**: WordPress locale formatını (`en_US`) JS/API formatına (`en-US`) dönüştürür
- **Çeviriye Hazır**: Tüm metinler `__()` / `_e()` gibi WordPress çeviri fonksiyonlarını kullanır; Loco Translate ile özelleştirilebilir

**Para Birimi Desteği:**
- **47 Para Birimi**: `CurrencyHelper` sınıfında tanımlanmış 47 para birimi sembolü
- **WooCommerce Önceliği**: WooCommerce aktifse para birimi WooCommerce ayarından alınır; değilse eklenti ayarından
- **Para Birimi Sembolleri**: Tüm para birimleri için Unicode sembol desteği
- **Para Birimi Konumu**: Sol / Sağ / Boşluklu + Boşluksuz (WooCommerce `currency_pos` ayarına uyumlu)
- **Genişletilebilir**: `mhmrentiva_currency_symbols` filtresi ile özel para birimi eklenebilir

**Desteklenen Para Birimleri:**
TRY, USD, EUR, GBP, JPY, CAD, AUD, CHF, CNY, INR, BRL, RUB, KRW, MXN, SGD, HKD, NZD, SEK, NOK, DKK, PLN, CZK, HUF, RON, BGN, HRK, RSD, UAH, BYN, KZT, UZS, KGS, TJS, TMT, AZN, GEL, AMD, AED, SAR, QAR, KWD, BHD, OMR, JOD, LBP, EGP, ILS

### 🔒 Güvenlik Özellikleri

MHM Rentiva, WordPress Coding Standards'ı (WPCS) izler ve aşağıdaki güvenlik pratiklerini titizlikle uygular:

- **Veri Temizleme (Sanitization)**: Tüm kullanıcı girdileri `sanitize_text_field()`, `absint()` ve eklentiye özel `Sanitizer::text_field_safe()` yardımcı sınıfı ile temizlenir.
- **Çıktı Güvenliği (Escaping)**: Tüm çıktılar bağlama uygun olarak `esc_html()`, `esc_attr()`, `esc_url()` veya `SecurityHelper::safe_output()` ile kaçırılır (XSS koruması).
- **SQL Enjeksiyon Önleme**: Veritabanı sorguları istisnasız `$wpdb->prepare()` kullanılarak parametize edilir.
- **Nonce Doğrulama**: Tüm form gönderimleri ve AJAX istekleri (`SecurityHelper::verify_ajax_request`) nonce kontrolü ile korunur.
- **Yetki Kontrolü**: Tüm admin işlemleri `current_user_can('manage_options')` ve hassas işlemler için ek yetki kontrolleri içerir.

### 🎁 Ek Hizmet Sistemi

**Ek Hizmet Yönetimi:**
- **Özel Yazı Türü**: Ek hizmetler için `mhmrentiva_addon` özel yazı türü (CPT)
- **Ek Hizmet Özellikleri**:
  - Başlık, açıklama ve fiyat
  - Ek hizmet başına etkinleştir/devre dışı bırak
  - Görüntüleme sırası ayarları
  - Fiyat görüntüleme seçenekleri
  - Çoklu seçim desteği
- **Rezervasyon Entegrasyonu**: Ek hizmetler rezervasyon toplamına otomatik eklenir
- **Toplu Eylemler**: Birden fazla ek hizmeti aynı anda etkinleştir/devre dışı bırak/ekle/kaldır
- **Ek Hizmet Ayarları**: Ek hizmet görüntüleme ve davranışı için genel ayarlar

### 📤 Veri Dışa Aktarma Sistemi

**Müşteri listesi:**
- **Biçim**: CSV (`customers-YYYY-AA-GG.csv`)
- **Kapsam**: Bütün liste, arama sonucu ya da seçilen satırlar
- **Konum**: `MHM Rentiva > Müşteriler`
- **Sınır yok**: Satır ya da tarih sınırı uygulanmaz

Rezervasyon ve rapor dışa aktarma ekranı MHM Rentiva Pro'dadır.

## 🚮 Silme Sistemi

**Silme Özellikleri:**
- **Veri Temizleme Seçeneği**: Eklenti silindiğinde tüm verileri kaldırma seçeneği
- **Varsayılan olarak kapalı**: Açılmazsa araçlar, rezervasyonlar ve ayarlar veritabanında kalır
- **Saklama kilidi**: Saklama süresi dolmamış rezervasyon belgeleri silinmez

---

## 🚀 Kurulum

### Adım 1: Eklentiyi Kur

MHM Rentiva WordPress.org eklenti dizininde yayınlanmıştır; olağan yol WordPress'in kendi
sunduğu yoldur:

1. WordPress yönetim panelinde **Eklentiler > Yeni Ekle** sayfasına gidin
2. **MHM Rentiva** araması yapın ve **Şimdi Kur**'a tıklayın
3. **Etkinleştir**'e tıklayın

Dizin sayfası: https://wordpress.org/plugins/mhm-rentiva/

Belirli bir yapıyı kurmak isterseniz — bu deponun bir sürümü ya da kendi derlediğiniz bir
paket — elle yükleyin:

1. ZIP'i bu deponun [Releases](https://github.com/MaxHandMade/mhm-rentiva/releases) sayfasından indirin
2. **Eklentiler > Yeni Ekle > Eklenti Yükle** sayfasında ZIP'i seçip **Şimdi Kur**'a tıklayın
3. **Etkinleştir**'e tıklayın

WooCommerce zorunludur ve etkinleştirme sırasında denetlenir: WooCommerce olmadan eklenti
etkinleşmez.

### Adım 2: İlk Kurulum

1. **WordPress Yönetimi > MHM Rentiva > Ayarlar** sayfasına gidin
2. Temel ayarları yapılandırın:
   - **Para Birimi**: Varsayılan para biriminizi seçin
   - **Tarih Formatı**: Tercih ettiğiniz tarih formatını ayarlayın
   - **Şirket Bilgileri**: Şirket detaylarınızı ekleyin
   - **E-posta Ayarları**: E-posta gönderen bilgilerini yapılandırın

### Adım 3: Gerekli Sayfaları Oluştur

Eklenti shortcode'lar için sayfaları otomatik olarak oluşturur veya manuel olarak oluşturabilirsiniz:

**Gerekli Sayfalar:**
- Hesabım sayfası (WooCommerce tarafından yönetilir; giriş, kayıt ve hesap yönetimi burada yapılır — `[rentiva_user_dashboard]` 6.2.0'da kullanımdan kaldırılmıştır, kullanmayın)
- Rezervasyon Formu sayfası (`[rentiva_booking_form]` kullanın)
- Araç Listesi/Grid sayfası (`[rentiva_vehicles_grid]` veya `[rentiva_vehicles_list]`)

**İsteğe Bağlı Sayfalar:**
- Arama sayfası (`[rentiva_unified_search]` kullanın)
- İletişim sayfası (`[rentiva_contact]` kullanın)

### Adım 4: Ödeme Ağ Geçitlerini Yapılandır

Çevrimiçi ödemeler **WooCommerce > Ayarlar > Ödemeler** altında kurduğunuz ödeme yöntemlerini kullanır.

### Adım 5: Araç Ekle

1. **Vehicles > Add New** sayfasına gidin.
2. Araç bilgilerini doldurun:
   - Başlık, açıklama, görseller
   - Günlük fiyat
   - Araç özellikleri
   - Özellikler ve ekipmanlar
   - Depozito ayarları
3. Aracı yayınlayın.

### Adım 6: Sezon Fiyatlarını Ayarla (isteğe bağlı)

1. **MHM Rentiva > Fiyat takvimi** sayfasına gidin.
2. Sezonları düzenleyin, özel dönem ekleyin, haftanın günü çarpanlarını girin.
3. On iki aylık ön izlemeyi kontrol edin, **Sezon ve özel dönem fiyatlarını uygula** kutusunu işaretleyip kaydedin.

### Adım 7: Rezervasyon Akışını Test Et

1. Rezervasyon formu sayfanızı ziyaret edin.
2. Tarihleri ve bir araç seçin.
3. Müşteri bilgilerini doldurun.
4. Test rezervasyonunu tamamlayın.
5. E-posta bildirimlerini doğrulayın.

---

## ⚙ Yapılandırma

### Genel Ayarlar

**Konum**: `MHM Rentiva > Ayarlar > Genel`

- **Para Birimi**: Varsayılan para birimini seçin (47 para birimi desteklenir)
- **Para Birimi Konumu**: Boşluklu/boşluksuz Sol/Sağ
- **Tarih Formatı**: Tarih görüntüleme formatını özelleştirin
- **Şirket Bilgileri**: İsim, web sitesi, e-posta, destek e-postası
- **Site URL'leri**: Rezervasyon, giriş, kayıt, hesap URL'leri

### Rezervasyon Ayarları

**Konum**: `MHM Rentiva > Ayarlar > Rezervasyon yönetimi`

- **Varsayılan Kiralama Günleri**: Rezervasyon formunun açıldığı kiralama süresi
- **İptal Son Tarihi**: Rezervasyon başlangıcından önceki saatler (varsayılan: 24)
- **Ödeme Son Tarihi**: Ödemeyi tamamlamak için gereken dakika (varsayılan: 30)
- **Otomatik İptal Etkin**: Ödenmemiş rezervasyonları otomatik iptal et
- **Onay E-postaları Gönder**: Rezervasyon e-postalarını aç/kapat
- **Hatırlatma E-postaları Gönder**: Rezervasyon hatırlatıcılarını etkinleştir
- **Admin Bildirimleri**: Yeni rezervasyonlarda yöneticiyi bilgilendir

### Fiyat Takvimi

**Konum**: `MHM Rentiva > Fiyat takvimi`

Sezonlar, özel dönemler, haftanın günü çarpanları ve temel fiyat çarpanı. 6.6.3'e kadar bu alanlar Ayarlar > Araç yönetimi altındaydı; güncelleme değerleri takvime taşır.

### Çevrimdışı Ödemeler

Personelin elle oluşturduğu rezervasyonlar nakit ya da havaleyle ödenebilir; ödeme rezervasyon ekranında kaydedilir. Bunun için ayrı bir ayar sayfası yoktur.

---

## 📖 Kullanım Kılavuzu

### Yöneticiler İçin

#### Araç Ekleme

1. **Araçlar > Yeni Ekle** sayfasına gidin
2. Araç başlığı ve açıklamasını girin
3. WordPress Medya Kütüphanesi kullanarak görseller yükleyin (üst sınır ayarlardan yönetilir)
4. Fiyatlandırmayı ayarlayın (günlük)
5. Araç özelliklerini ekleyin
6. Yayınlayın

#### Rezervasyon Yönetimi

1. **Rezervasyonlar** sayfasına gidin
2. Filtreleri kullanarak belirli rezervasyonları bulun
3. Rezervasyona tıklayarak düzenleyin
4. Durumu değiştirin, notlar ekleyin, iadeleri işleyin

---

## 🎯 Shortcode Referansı

Eklenti, esnek yerleşimler için kapsamlı bir shortcode setine sahiptir.

### Rezervasyon & Araç Görüntüleme
- `[rentiva_booking_form]` — Ana rezervasyon formu (ID parametresi alabilir).
- `[rentiva_vehicles_grid]` — Araçları grid (ızgara) görünümünde listeler.
- `[rentiva_vehicles_list]` — Araçları liste görünümünde listeler.
- `[rentiva_featured_vehicles]` — Öne çıkan araçları (slider/grid) gösterir.
- `[rentiva_vehicle_details]` — Tek bir aracın detaylarını gösterir.
- `[rentiva_search_results]` — Arama sonuçları listesi.
- `[rentiva_unified_search]` — Gelişmiş tekil arama formu.
- `[rentiva_availability_calendar]` — Araç müsaitlik takvimi.
- `[rentiva_vehicle_comparison]` — Araçları yan yana karşılaştırır.
- `[rentiva_contact]` — İletişim formu.
- `[rentiva_testimonials]` — Müşteri yorumları slider'ı.
- `[rentiva_vehicle_rating_form]` — Araç değerlendirme formu.

### Müşteri Paneli
- `[rentiva_user_dashboard]` — 6.2.0'da kullanımdan kaldırılmıştır; müşterileri WooCommerce Hesabım sayfasına yönlendiren bir uyarı gösterir. 7.0'da kaldırılacaktır.
- `[rentiva_my_bookings]` — Müşterinin mevcut ve geçmiş rezervasyonları.
- `[rentiva_my_favorites]` — Favoriye eklenen araçlar listesi.
- `[rentiva_payment_history]` — Ödeme geçmişi ve makbuz detayları.

---

## 🔌 REST API Dokümantasyonu

### Temel URL (Base URL)
```
/wp-json/mhm-rentiva/v1
```

### Kimlik Doğrulama (Auth)
İstekler, eklentinin kendi sayfalarının bastığı standart WordPress REST nonce'unu (`X-WP-Nonce`, eylem `wp_rest`) taşır; müsaitlik uçları bunu `AuthHelper::verifyAuth()` ile doğrular.

Lite'ta API anahtarı ya da üçüncü taraf belirteci yoktur; REST API eklentinin kendi ekranlarına hizmet eder.

### Hız Sınırlama (Rate Limiting)
Müsaitlik uçları `RateLimiter` ile IP başına sınırlanır — varsayılan dakikada 60 istek.

### Oturum Gerektirmeyen Uçlar
- `GET|POST /availability` — Araç verilen tarihlerde müsait mi (durum, fiyat, para birimi).
- `GET|POST /availability/with-alternatives` — Aynı kontrol; istenen araç doluysa alternatif araçlarla.
- `GET /vehicles/{id}/blocked-dates` — Aracın rezerve edilemeyeceği tarihler.

İlk iki uç geçerli bir `X-WP-Nonce` ister (oturum değil); `blocked-dates` nonce istemez.

Bu ad alanındaki diğer rotalar yönetim ekranlarını (pano, fiyat takvimi, örnek araçlar, müşteriler, iletişim mesajları, kısa kod sayfaları, hakkında) besler ve yönetici düzeyi yetki ister (`manage_options`; müşteriler: `edit_users` / `delete_users`). MHM Rentiva Pro kendi rotalarını ekler (lokasyonlar, bayi ve müşteri hesabı özellikleri).

---

## 📁 Proje Yapısı

```text
mhm-rentiva/
├── assets/                 # CSS, JS, Grafikler (Minify edilmiş)
├── languages/              # Dil dosyaları (.pot, .po, .mo)
├── src/                    # PSR-4 Çekirdek PHP (MHMRentiva\*)
│   ├── Admin/              # Yönetim Paneli Kontrolcüleri ve Servisler
│   ├── Api/                # Özel REST API Uç Noktaları
│   ├── Blocks/             # Gutenberg Blok tanımlamaları
│   ├── CLI/                # WP-CLI Komutları
│   ├── Core/               # Finansal motor ve Temel Servisler
│   ├── Helpers/            # Yardımcı ve Temizleme sınıfları
│   ├── Integrations/       # Dış dünya köprüleri (WooCommerce vb.)
│   └── Plugin.php          # Ana başlatıcı sınıf
├── templates/              # Ön yüz ve E-posta şablonları
├── mhm-rentiva.php         # Ana giriş dosyası
└── uninstall.php           # Silme işlemi temizlik dosyası
```

---

## 📋 Gereksinimler

### WordPress & PHP
- **Minimum WordPress**: 7.0
- **Test Edilen**: 7.2
- **Minimum PHP**: 8.2 (Önerilen: 8.3+)
- **Bellek Limiti**: Minimum 128MB (256MB önerilir)

### Gerekli Uzantılar
- `json` — API ve ayarlar için
- `mbstring` — Çoklu dil desteği için
- `imagick` veya `gd` — Araç görselleri için

### Bağımlılıklar
- **WooCommerce**: Aktif olmalıdır (Ön yüz ödemeleri ve müşteri yönetimi için).
- **Veritabanı**: MySQL 5.7+ veya MariaDB 10.3+.

---

## 🛠 Geliştirme

### Kod Standartları
- **PSR-4 Autoloading**: `MHMRentiva\*` namespace yapısı.
- **Strict Types**: Tüm dosyalarda `declare(strict_types=1);` zorunluluğu.
- **Prefixing**: Fonksiyonlar, kancalar ve seçenekler için `mhmrentiva_`, sınıflar için `MHMRentiva` prefixi.
- **Güvenlik**: Raw SQL yasaktır, her zaman `$wpdb->prepare()` kullanılır.

### 🧪 Otomatik Test Süiti
- **PHPUnit**: 8.159 test / 43.871 doğrulama (v6.7.0).
- **CI Matrisi**: ubuntu-latest üzerinde 13 kontrol. PHPCS, PHPStan ve Plugin Check PHP 8.3 üzerinde çalışır. PHPUnit PHP 8.2, 8.3, 8.4 ve 8.5 ile son WordPress ve WooCommerce 11.4 üzerinde, ayrıca desteklenen en eski sürümlerle (PHP 8.2, WordPress 7.0, WooCommerce 11.1) bir satırda çalışır; her PHPUnit satırı tek site işi ve ayrı bir multisite işi olarak koşar.
- **PHPCS**: Kendi ruleset'i üzerinden WordPress Coding Standards uygulanır (43 belgelenmiş istisna), 0 hata.
- **Belgelenmiş Baseline**: 0 hata; atlanan test: 29 (tek site), 11 (tüm süit multisite olarak) — v6.7.0 CI ölçümü.

### ⚓ Geliştirici Kancaları (Hooks)

#### Önemli Filtreler (Filters)
- `mhmrentiva_currency_symbols` — Desteklenen para birimi sembollerini değiştirir.
- `mhmrentiva_attribute_registry` — Kısa kod, blok ve bileşen özniteliklerinin izinli listesini genişletir.

#### Önemli Aksiyonlar (Actions)
- `mhmrentiva_booking_created` — Yeni rezervasyon oluşturulduğunda tetiklenir.
- `mhmrentiva_booking_status_changed` — Rezervasyon durumu değiştiğinde tetiklenir.
- `mhmrentiva_email_sent` — Sistem tarafından bir e-posta gönderildiğinde tetiklenir.

---

## ⚛ Modern React Admin Arayüzü

Altı yönetim ekranı REST API destekli React uygulamasıdır; araç, rezervasyon ve ek hizmet listeleri ile ayarlar sunucuda çizilen WordPress ekranlarıdır.

**React ekranları:**

| Sayfa | Sürüm | React Bileşenleri | REST Uç Noktaları |
| :--- | :---: | :--- | :--- |
| **Dashboard** | v4.36.0 | DashboardPage, StatsCards, RecentBookings, QuickActions | `/mhm-rentiva/v1/dashboard/*` |
| **Müşteriler** | v4.39.0 | CustomerTable, CustomerPanel, SearchBar, FilterBar, Pagination | `/mhm-rentiva/v1/customers`, `/customers/{id}`, `/customers/bulk` |
| **Shortcode Sayfaları** | v4.49.0 | ShortcodePagesPage, ShortcodeTable, StatusBadge | `/mhm-rentiva/v1/shortcode-pages/*` |
| **İletişim Mesajları** | — | `src-react/admin/contact-messages/` | `/mhm-rentiva/v1/contact-messages/*` |
| **Fiyat takvimi** | v6.7.0 | `src-react/admin/pricing-calendar/` | `/mhm-rentiva/v1/pricing-calendar`, `/pricing-calendar/preview` |
| **Hakkında** | v5.0.0 | AboutPage, TabNav, GeneralTab, SystemTab, SupportTab, DeveloperTab | `/mhm-rentiva/v1/about` |

**Mimari Öne Çıkanlar:**
- **REST API Önce**: Tüm veriler kimlik doğrulamalı WP REST API uç noktaları üzerinden alınır (yönetici düzeyi yetkiler)
- **Paylaşılan Bileşen Kütüphanesi**: `shared/admin.css` — stats grid, KPI kutuları, durum rozetleri, sayfalama tüm sayfalarda ortaklaştırıldı
- **jQuery Bağımlılığı Yok**: Tüm sayfalar React 18 hook'ları, fetch API ve wp.i18n kullanır
- **Mobil Duyarlı**: Tüm admin sayfaları WP admin breakpoint'lerinde (782px / 480px) tam duyarlı
- **WP Flash Deseni**: Eylem sonrası bildirimler `wp_localize_script` flash anahtarı ile iletilir (React yüklenmeden önce `common.js` tarafından silinen URL parametreleri değil)
- **Build Pipeline**: Webpack + `npm run build` ile `src-react/` → `build/admin/` sayfa başına derlenir

---

## 🤝 Katkıda Bulunma

Katkılarınızı bekliyoruz! Lütfen şu yönergeleri izleyin:

1. **Depoyu fork edin**
2. **Özellik dalı oluşturun**: `git checkout -b feature/YeniOzellik`
3. **Kod standartlarına uyun**: WordPress Kodlama Standartları
4. **Net commit mesajları yazın**: Conventional commits kullanın
5. **Kapsamlı test yapın**: Tüm işlevleri test edin
6. **Pull request gönderin**: Değişikliklerin açıklamasını ekleyin

---

## 📝 Değişiklik Geçmişi (Changelog)

Tüm sürüm geçmişi [`changelog.json`](changelog.json) (İngilizce) ve [`changelog-tr.json`](changelog-tr.json) (Türkçe) dosyalarında tutulur ve [mhm-rentiva-docs/blog](https://maxhandmade.github.io/mhm-rentiva-docs/blog) sitesinde blog yazıları olarak yayınlanır.

Asset'leri içeren GitHub yayınları için [Releases](https://github.com/MaxHandMade/mhm-rentiva/releases) sayfasına bakın.

---

## 📄 Lisans

Bu proje **GPL-2.0+** lisansı altında lisanslanmıştır. Detaylar için [LICENSE](LICENSE) dosyasına bakın.

---

## 👨‍💻 Geliştirici

**MaxHandMade**
- Website: [wpalemi.com](https://wpalemi.com)
- Destek: support@wpalemi.com

---

## 📞 Destek

Sorular, sorunlar veya özellik istekleri için:
- **E-posta**: support@wpalemi.com
- **Website**: https://wpalemi.com

---

## ⭐ Projeyi Yıldızlayın

Bu eklentiyi faydalı bulursanız, lütfen GitHub'da yıldız vermeyi düşünün!

---

**WordPress topluluğu için ❤️ ile yapıldı**




