# Çevrimdışı Barkodlu Satış

Bu ekran **satış yapılan tek kasa bilgisayarında** çalışır. Aynı ağda ikinci bir bilgisayar veya yerel sunucu gerektirmez. Normal Barkodlu Satış ekranındaki **Çevrimdışı Kasa** bağlantısıyla açılır.

## İlk kurulum

1. Kasa bilgisayarında, kullanılacak Chrome profiliyle Bitke Muhasebe'ye giriş yapın.
2. Çevrimdışı Kasa ekranını açın ve **Ürünleri güncelle** düğmesine basın. Ürün sayısı ve son güncelleme zamanı görünmelidir.
3. Aynı bilgisayarda interneti kapatıp sayfayı yeniden açın. Önceden indirilen ürünler görünüyorsa hazırlık tamamdır.
4. İnterneti açın ve **Bekleyenleri aktar** düğmesini kontrol edin.

Ürün fiyatı, barkod veya veresiye kişi listesi değiştiğinde kasa internetliyken ürünleri yeniden güncelleyin. İndirilen ürün listesi yalnızca bu tarayıcı profilinde saklanır.

## İnternet yokken

- Ürünü okutun veya arayın, miktarı ve varsa iskontoyu girin, ödeme türünü seçip satışı kaydedin.
- Geçici fişte `ÇEV` numarası ve **Bitke sistemine aktarım bekliyor** uyarısı bulunur. Resmî POS fiş numarası internet geldiğinde verilir.
- Bekleyen satışlar bilgisayardaki tarayıcı verisinde tutulur. **Bekleyenleri dosyaya kaydet** ile ayrıca kopya alın. Tarayıcı verilerini temizlemeyin; başka tarayıcı profiline geçmeyin.
- Veresiye kişi listesi son indirilen listedir. İnternet yokken yapılan stok ve veresiye işlemleri diğer ekranlara henüz yansımaz.

## Bağlantı geri geldiğinde

1. Aynı kasa kullanıcısıyla Bitke Muhasebe'ye giriş yapın.
2. Çevrimdışı Kasa ekranında **Bekleyenleri aktar** düğmesine basın. Bağlantı açıldığında ekran da aktarımı dener.
3. Bekleyen sayısının sıfırlandığını ve satışların `POS-` fiş numarası aldığını kontrol edin. Aktarımı bekleyen satır varsa ekrandaki hatayı inceleyin; kaydı silmeyin.

Aktarım aynı satış kimliğiyle tekrarlansa da Bitke ikinci fiş açmaz. Satışın yerel tarihi ve okutulduğu andaki fiyat kullanılır. Ürün sistemden kalıcı silinmişse veya satış 30 günden eskiyse kayıt otomatik aktarılamaz; bekleyen kayıt ve dışa aktarılan dosya ile elle incelenmelidir.

Bu ekran yeni barkodlu satışı kapsar. Ürün tanımlama, değişim ve veresiye tahsilatı internetliyken normal ekrandan yapılır.
