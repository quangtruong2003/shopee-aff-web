<?php

namespace Database\Seeders;

use App\Models\Article;
use App\Models\ArticleCategory;
use Illuminate\Database\Seeder;

class ArticleSeeder extends Seeder
{
    public function run(): void
    {
        $categories = [];
        $categories['hoan-tien'] = ArticleCategory::query()->firstOrCreate(['slug' => 'hoan-tien'], ['name' => 'Hoàn tiền Shopee', 'description' => 'Quy trình mua sắm qua liên kết tiếp thị, ghi nhận đơn hàng và rút tiền.'])->id;
        $categories['voucher'] = ArticleCategory::query()->firstOrCreate(['slug' => 'voucher'], ['name' => 'Voucher và săn sale', 'description' => 'Cách tra cứu mã, điều kiện ưu đãi và so sánh chi phí.'])->id;
        $categories['lich-su-gia'] = ArticleCategory::query()->firstOrCreate(['slug' => 'lich-su-gia'], ['name' => 'Lịch sử giá', 'description' => 'Cách đọc dữ liệu giá, so sánh sản phẩm và đánh giá mức ưu đãi.'])->id;

        foreach (self::drafts() as [$slug, $title, $summary, $category, $body]) {
            Article::query()->firstOrCreate(['slug' => $slug], [
                'title' => $title,
                'summary' => $summary,
                'body' => $body,
                'article_category_id' => $categories[$category],
                'status' => 'draft',
                'reviewed' => false,
            ]);
        }
    }

    public static function drafts(): array
    {
        return [
            ['cach-tao-link-hoan-tien-shopee', 'Cách tạo link hoàn tiền Shopee', 'Hướng dẫn tạo link theo dõi đơn mua hàng và kiểm tra trạng thái tiền hoàn.', 'hoan-tien', '## Các bước

1. Đăng nhập vào nền tảng.
2. Sao chép link sản phẩm trên Shopee và dán vào công cụ tạo link.
3. Mở link vừa tạo, kiểm tra sản phẩm và hoàn thành đơn trên Shopee.
4. Theo dõi đơn trong tài khoản sau khi hệ thống nhận dữ liệu đối soát.

## Lưu ý

Tiền hoàn phụ thuộc vào việc ghi nhận và xác nhận đơn đủ điều kiện; không phải khoản giảm trực tiếp trên trang thanh toán. Không chia sẻ mật khẩu hoặc OTP với người khác.'],
            ['hoan-tien-shopee-la-gi', 'Hoàn tiền Shopee là gì?', 'Phân biệt tiền hoàn từ tiếp thị liên kết với giảm giá trực tiếp và hoàn tiền khi trả hàng.', 'hoan-tien', '## Hiểu đúng về tiền hoàn

Khi mua qua liên kết tiếp thị và đơn được ghi nhận đủ điều kiện, nền tảng có thể nhận hoa hồng từ chương trình Affiliate. Một phần hoa hồng đó được chia lại cho người mua theo điều kiện của nền tảng. Khoản này không phải tiền giảm trực tiếp tại bước thanh toán.

## Ba khoản dễ nhầm lẫn

- Voucher: mức giảm được xác nhận trong đơn khi thanh toán.
- Tiền hoàn từ Affiliate: khoản nhận sau khi có dữ liệu ghi nhận và đối soát.
- Hoàn tiền khi trả hàng: quy trình xử lý giao dịch mua hàng của Shopee, không phải thu nhập Affiliate.

## Bắt đầu đúng cách

Đăng nhập, tạo link tại [công cụ hoàn tiền](/), mở link mới và hoàn tất mua sắm trên Shopee. Kiểm tra [đơn hàng](/orders) khi có dữ liệu đối soát. Đọc [điều kiện hoàn tiền](/chinh-sach-hoan-tien) trước khi đặt hàng.'],
            ['cach-mua-hang-shopee-duoc-hoan-tien', 'Cách mua hàng Shopee được hoàn tiền', 'Quy trình từ tạo link đến kiểm tra đơn hàng và số dư khả dụng.', 'hoan-tien', '## Trước khi mua

Đăng nhập vào nền tảng, xác định đúng sản phẩm và phân loại trên Shopee. Sao chép liên kết sản phẩm, dán vào [công cụ tạo link](/) và đợi kết quả hợp lệ.

## Khi đặt hàng

Mở link vừa tạo. Kiểm tra người bán, số lượng, phân loại, giá và điều kiện voucher. Thanh toán trên Shopee, không chuyển tiền mua hàng cho bên tạo link. Không mặc định mọi đơn qua link đều được hoàn.

## Sau khi đặt hàng

Vào [trang đơn hàng](/orders) để kiểm tra trạng thái sau khi hệ thống nhận dữ liệu. Nếu chưa xuất hiện, lưu lại mã đơn và thời điểm đặt. Tiền đang chờ đối soát chưa phải số dư khả dụng. Đọc [điều kiện hoàn tiền](/chinh-sach-hoan-tien) để hiểu các trường hợp không đủ điều kiện.'],
            ['vi-sao-don-hang-khong-duoc-hoan-tien', 'Vì sao đơn hàng Shopee không được hoàn tiền?', 'Checklist kiểm tra khi đơn mua chưa được ghi nhận hoặc bị từ chối.', 'hoan-tien', '## Phân biệt chưa ghi nhận và bị từ chối

Đơn chưa xuất hiện có thể do dữ liệu đối soát chưa được chuyển về. Đơn đã bị từ chối hoặc hủy là một trạng thái khác. Không thể kết luận chỉ từ số tiền dự kiến ban đầu.

## Checklist tự kiểm tra

- Bạn đã đăng nhập trước khi tạo liên kết chưa?
- Bạn có mở đúng link vừa tạo và mua đúng sản phẩm, phân loại không?
- Đơn có bị hủy, trả hàng hoặc điều chỉnh giá trị không?
- Trạng thái trên [trang đơn hàng](/orders) đang là gì?

## Khi cần hỗ trợ

Chuẩn bị mã đơn, thời điểm đặt, thông tin sản phẩm và trạng thái ghi nhận; sử dụng [kênh hỗ trợ](/lien-he). Không gửi mật khẩu, OTP hoặc thông tin thẻ. Đội ngũ vận hành cần đối chiếu dữ liệu thực tế trước khi đưa ra kết luận.'],
            ['bao-lau-nhan-tien-hoan-shopee', 'Bao lâu nhận được tiền hoàn Shopee?', 'Giải thích các giai đoạn đối soát thay vì hứa hẹn số ngày cố định.', 'hoan-tien', '## Vì sao không có một thời gian cố định?

Khoản hoàn phụ thuộc việc chương trình tiếp thị ghi nhận đơn, xác nhận điều kiện và chuyển dữ liệu đối soát. Việc đơn đã giao hàng không tự động chứng minh tiền hoàn đã khả dụng.

## Các giai đoạn

1. Mua hàng và chờ dữ liệu ghi nhận.
2. Đơn xuất hiện trong hệ thống, số tiền có thể còn là dự kiến.
3. Đơn được đối soát; trạng thái được xác nhận hoặc điều chỉnh.
4. Khoản đủ điều kiện chuyển vào số dư khả dụng theo quy trình nền tảng.

## Kiểm tra

Xem [đơn hàng](/orders) và [ví hoàn tiền](/wallet). Nếu cần đối chiếu, liên hệ hỗ trợ và cung cấp mã đơn. Không nên chi tiêu dựa trên khoản hoàn còn đang chờ.'],
            ['cach-rut-tien-hoan-shopee', 'Cách rút tiền hoàn Shopee về ngân hàng', 'Kiểm tra số dư khả dụng, hạn mức và thông tin ngân hàng trước khi yêu cầu rút.', 'hoan-tien', '## Điều kiện trước khi rút

Đăng nhập và mở [ví hoàn tiền](/wallet). Kiểm tra số dư khả dụng, hạn mức rút và phí (nếu có) đang hiển thị trong tài khoản. Các điều kiện có thể được cấu hình thay đổi; không dùng một con số cũ từ bài viết làm căn cứ.

## Tạo yêu cầu

Chọn số tiền rút, nhập đúng ngân hàng, số tài khoản và tên chủ tài khoản theo biểu mẫu. Kiểm tra lại trước khi xác nhận. Chỉ nhập thông tin trên trang chính thức của nền tảng.

## Theo dõi xử lý

Theo dõi trạng thái yêu cầu và lịch sử giao dịch trong ví. Nếu có sai sót, sử dụng [kênh hỗ trợ](/lien-he), không gửi OTP hoặc mật khẩu ngân hàng.'],
            ['cach-su-dung-ma-giam-gia-shopee', 'Cách sử dụng mã giảm giá Shopee hiệu quả', 'Kiểm tra loại voucher, điều kiện sử dụng và tổng tiền thanh toán.', 'voucher', '## Tìm mã phù hợp

Mở [kho voucher](/ma-giam-gia-shopee), chọn loại ưu đãi phù hợp: [toàn sàn](/ma-giam-gia-shopee/toan-san), [voucher shop](/ma-giam-gia-shopee/voucher-shop) hoặc [freeship](/ma-giam-gia-shopee/freeship). Dữ liệu có thể thay đổi, mã đang trong thời hạn không chắc chắn còn lượt.

## Kiểm tra trước khi đặt

Đọc đơn tối thiểu, giảm tối đa, sản phẩm áp dụng, thời hạn, tài khoản và hình thức thanh toán. Nhập hoặc chọn voucher trong Shopee, sau đó xác nhận tổng tiền. Chỉ mua nếu mức giá cuối cùng phù hợp.

## Tài liệu chính thức

Tham khảo [hướng dẫn tìm và sử dụng voucher của Shopee](https://help.shopee.vn/portal/4/article/79336) và kiểm tra điều kiện từng mã trên ứng dụng.'],
            ['cach-kiem-tra-lich-su-gia-shopee', 'Cách kiểm tra lịch sử giá Shopee', 'Đọc các mốc giá thực tế để đánh giá mức giá đang thấy trên Shopee.', 'lich-su-gia', '## Dùng công cụ lịch sử giá

Mở [trang lịch sử giá](/lich-su-gia-shopee) và chọn sản phẩm đã có dữ liệu. Với sản phẩm khác, có thể thử [công cụ tạo link](/) để xem thông tin nếu nguồn dữ liệu hỗ trợ.

## Cách đọc dữ liệu

Mức thấp nhất và cao nhất được tính từ các mốc giá ghi nhận trong phạm vi dữ liệu. Không nên coi đó là mức giá tuyệt đối trong toàn bộ vòng đời sản phẩm. Ngày không có mốc ghi nhận không chứng minh giá không thay đổi.

## So sánh đúng

So sánh cùng shop, cùng phiên bản và cùng điều kiện mua. Giá vận chuyển, voucher và phân loại có thể làm tổng tiền khác giá được ghi nhận. Kiểm tra giá thực tế tại bước thanh toán.'],
            ['cach-san-sale-shopee', 'Cách săn sale Shopee hiệu quả', 'Quy trình chuẩn bị trước sự kiện sale và kiểm tra giá cuối cùng.', 'voucher', '## Chuẩn bị trước sale

Xác định sản phẩm thực sự cần, ngân sách và mức giá có thể chấp nhận. Xem [lịch sử giá](/lich-su-gia-shopee) nếu có dữ liệu, đọc đánh giá trên Shopee và kiểm tra nhà bán.

## Trong đợt sale

Tra cứu [voucher](/ma-giam-gia-shopee) và [deal](/san-deal-shopee), kiểm tra thời gian bắt đầu, đơn tối thiểu và hạn mức giảm. Không đặt thêm sản phẩm không cần thiết chỉ để đủ điều kiện voucher. Một mã giảm lớn vẫn có thể không tiết kiệm nếu giá gốc cao hơn.

## Trước khi thanh toán

So sánh tổng tiền sau giảm, phí vận chuyển và số tiền có thể hoàn (nếu đủ điều kiện). Tiền hoàn dự kiến là khoản có điều kiện, không phải giảm giá chắc chắn. Tham khảo thêm [hướng dẫn săn sale từ Shopee](https://shopee.vn/blog/cach-san-sale-shopee/).'],
            ['cach-nhan-biet-giam-gia-ao', 'Cách đánh giá một mức giảm giá có thực sự tốt', 'So sánh dữ liệu lịch sử, tổng giá thanh toán và cùng phiên bản sản phẩm.', 'lich-su-gia', '## Không chỉ nhìn phần trăm giảm

Một sản phẩm có nhãn giảm 50% chưa chắc rẻ hơn mức thường bán. Tỷ lệ giảm phụ thuộc giá tham chiếu và có thể không phản ánh tổng tiền phải trả.

## So sánh có căn cứ

- Xem [lịch sử giá](/lich-su-gia-shopee) nếu có đủ mốc dữ liệu.
- Đối chiếu cùng shop, phân loại, dung tích hoặc bộ phụ kiện.
- Tính phí vận chuyển và mức voucher thực sự áp dụng.
- Không cộng tiền hoàn dự kiến vào khoản giảm chắc chắn.

## Quyết định mua

Nếu giá hôm nay cao hơn mức bạn chấp nhận, bạn có thể chờ hoặc chọn sản phẩm khác. Dữ liệu lịch sử không phải dự báo giá tương lai và không đủ để kết luận người bán gian lận.'],
            ['phan-biet-tien-hoan-va-voucher', 'Tiền hoàn Shopee và voucher khác nhau thế nào?', 'Cách tính chi phí thực trả và phân biệt khoản giảm chắc chắn với khoản hoàn đang chờ.', 'hoan-tien', '## Ví dụ tính tiền

Giả sử sản phẩm có giá 300.000 đồng, phí vận chuyển 20.000 đồng và voucher áp dụng thực tế 30.000 đồng. Tổng tiền cần thanh toán là 290.000 đồng. Nếu hệ thống hiển thị thêm tiền hoàn dự kiến 15.000 đồng, không được trừ khoản đó khỏi số tiền cần chuẩn bị. Chỉ sau khi đơn được xác nhận và khoản hoàn khả dụng, chi phí ròng mới có thể là 275.000 đồng.

## Kiểm tra từng khoản

- Đối chiếu voucher và phí vận chuyển tại màn hình thanh toán Shopee.
- Kiểm tra tiền hoàn dự kiến trên [công cụ tạo link](/) nếu có dữ liệu.
- Theo dõi trạng thái tại [đơn hàng](/orders) và số dư tại [ví](/wallet).
- Đọc [điều kiện hoàn tiền](/chinh-sach-hoan-tien) khi đơn bị hủy hoặc trả hàng.

Ví dụ chỉ dùng để minh họa phép tính, không phải tỷ lệ hoàn hay ưu đãi đang áp dụng.'],
            ['tien-hoan-du-kien-va-kha-dung', 'Tiền hoàn dự kiến và số dư khả dụng khác nhau ra sao?', 'Đọc đúng trạng thái đơn hàng và số dư ví trước khi yêu cầu rút tiền.', 'hoan-tien', '## Đọc hai số liệu theo mục đích

Tiền hoàn dự kiến dùng để tham khảo, có thể thay đổi khi dữ liệu đối soát được cập nhật. Số dư khả dụng là khoản hệ thống cho phép sử dụng để yêu cầu rút theo điều kiện hiện tại. Không dùng tổng tiền dự kiến để suy ra số tiền có thể rút.

## Tình huống thường gặp

Nếu một đơn đã xuất hiện nhưng đang chờ xác nhận, bạn chưa nên cộng tiền hoàn của đơn đó vào ngân sách cá nhân. Nếu đã có số dư khả dụng nhưng không đủ hạn mức rút, kiểm tra điều kiện hiển thị tại [ví](/wallet). Khi số dư không khớp với kỳ vọng, đối chiếu lịch sử giao dịch và [đơn hàng](/orders).

## Khi cần đối chiếu

Ghi lại mã đơn, trạng thái và thời điểm kiểm tra rồi liên hệ [hỗ trợ](/lien-he). Không gửi OTP hoặc mật khẩu.'],
            ['checklist-truoc-khi-mua-qua-link-hoan-tien', 'Checklist trước khi mua qua link hoàn tiền Shopee', 'Kiểm tra liên kết, sản phẩm, điều kiện ưu đãi và trạng thái đăng nhập trước khi thanh toán.', 'hoan-tien', '## Kiểm tra liên kết

- Sao chép link sản phẩm từ ứng dụng hoặc website Shopee.
- Đăng nhập nền tảng và tạo liên kết mới tại [trang đổi link](/).
- Kiểm tra tên miền đích, tên shop, sản phẩm và phân loại sau khi mở link.

## Kiểm tra giá và điều kiện

Xem giá tại bước thanh toán, phí vận chuyển, điều kiện voucher và khả năng hoàn tiền. Nếu giá hoặc sản phẩm không đúng, dừng lại và kiểm tra lại liên kết. Không thanh toán bên ngoài Shopee hoặc gửi thông tin đăng nhập cho người khác.

## Sau khi mua

Giữ mã đơn và thời điểm mua để đối chiếu nếu cần. Theo dõi [đơn hàng](/orders); không mặc định đơn chắc chắn được hoàn.'],
            ['bao-mat-khi-dung-dich-vu-hoan-tien', 'Cách bảo mật tài khoản khi sử dụng dịch vụ hoàn tiền', 'Nhận biết link giả, bảo vệ thông tin đăng nhập và thông tin ngân hàng.', 'hoan-tien', '## Kiểm tra địa chỉ website

Truy cập trực tiếp hoantienshopee.online thay vì mở đường dẫn lạ từ tin nhắn. Kiểm tra tên miền thật, không chỉ biểu tượng ổ khóa. Khi mua hàng, xác nhận mình đang ở Shopee trước khi nhập thông tin thanh toán.

## Giữ thông tin cá nhân an toàn

Không cung cấp mật khẩu, OTP, mã khôi phục hoặc số thẻ qua tin nhắn. Chỉ nhập thông tin ngân hàng tại biểu mẫu rút tiền chính thức khi cần; đọc lại tên tài khoản và số tài khoản trước khi xác nhận.

## Nếu nghi ngờ bị giả mạo

Dừng giao dịch, đổi mật khẩu liên quan nếu đã nhập vào trang đáng ngờ, kiểm tra tài khoản ngân hàng và liên hệ đơn vị liên quan. Dùng [trang liên hệ](/lien-he) để kiểm tra kênh hỗ trợ của nền tảng. Xem [chính sách bảo mật](/chinh-sach-bao-mat) để hiểu cách thông tin được xử lý.'],
            ['voucher-shopee-khong-ap-dung-duoc', 'Vì sao mã giảm giá Shopee không áp dụng được?', 'Cách phân biệt mã hết hạn, chưa đến giờ, hết lượt và không đáp ứng điều kiện đơn hàng.', 'voucher', '## Kiểm tra theo thứ tự

1. Đọc thời hạn và múi giờ; mã chưa đến giờ không giống mã hết hạn.
2. Kiểm tra đơn tối thiểu, shop, sản phẩm và phương thức thanh toán được áp dụng.
3. Kiểm tra giới hạn lượt dùng và điều kiện theo tài khoản trong Shopee.
4. Nếu vẫn không áp dụng, xem thông báo tại màn hình thanh toán thay vì thử mua thêm sản phẩm không cần thiết.

## Dữ liệu ở kho voucher

[Kho voucher](/ma-giam-gia-shopee) tổng hợp thông tin từ nguồn dữ liệu. Trạng thái chưa xác minh nghĩa là dữ liệu không đủ để kết luận mã còn dùng được. Ngay cả mã trong thời hạn cũng có thể hết lượt hoặc không phù hợp tài khoản.

## Khi chọn mã khác

So sánh tổng tiền sau giảm và vận chuyển. Không dựa riêng vào phần trăm giảm hoặc tiền hoàn dự kiến.'],
            ['cach-tinh-giam-toi-da-voucher', 'Cách tính giảm tối đa và đơn tối thiểu của voucher Shopee', 'Ví dụ tính ưu đãi theo phần trăm, trần giảm và điều kiện giá trị đơn.', 'voucher', '## Hiểu mức giảm tối đa

Ví dụ một mã giả định giảm 15%, tối đa 40.000 đồng, yêu cầu đơn tối thiểu 200.000 đồng. Với giá trị được tính ưu đãi 200.000 đồng, mức giảm theo tỷ lệ là 30.000 đồng. Với 400.000 đồng, phép tính 15% ra 60.000 đồng nhưng trần giả định chỉ cho giảm 40.000 đồng.

## Không nhầm giá trị giỏ và giá trị đủ điều kiện

Một số điều kiện có thể chỉ tính sản phẩm được áp dụng. Phí vận chuyển hay phần hàng không đủ điều kiện không nhất thiết được tính vào đơn tối thiểu. Đọc mô tả của mã và xác nhận số tiền giảm tại Shopee.

## So sánh hai mã

Nếu một mã giảm số tiền cố định và một mã giảm theo phần trăm, tính cả hai trên cùng giá trị đủ điều kiện. Dùng [kho mã giảm giá](/ma-giam-gia-shopee) để tra cứu, nhưng quyết định dựa trên tổng thanh toán thực tế. Các số trên chỉ là ví dụ minh họa.'],
            ['voucher-freeship-va-phi-van-chuyen', 'Voucher freeship Shopee: cách kiểm tra phí vận chuyển còn lại', 'Phân biệt miễn phí vận chuyển toàn bộ với mức hỗ trợ vận chuyển có giới hạn.', 'voucher', '## Freeship không nhất thiết bằng 0 đồng

Mã hỗ trợ vận chuyển có thể giới hạn mức giảm, khu vực giao hàng, đơn tối thiểu hoặc đơn vị vận chuyển. Chỉ tên mã không đủ để khẳng định phí vận chuyển cuối cùng.

## Ví dụ

Giả sử phí vận chuyển là 35.000 đồng và mã giả định hỗ trợ tối đa 25.000 đồng. Nếu đơn đủ điều kiện, phí còn lại là 10.000 đồng. Nếu mã không áp dụng, phí có thể giữ nguyên. Đây không phải mức hỗ trợ hiện hành.

## Trước khi xác nhận đơn

Chọn địa chỉ và phương thức giao hàng đúng, thử mã trong Shopee, xem phí sau ưu đãi và tổng tiền. Tham khảo [kho voucher](/ma-giam-gia-shopee) và chỉ mua thêm hàng nếu thực sự cần.'],
            ['so-sanh-gia-shopee-giua-cac-shop', 'Cách so sánh giá Shopee giữa các shop công bằng', 'So sánh cùng phiên bản, bảo hành, vận chuyển và chi phí thực trả thay vì chỉ nhìn giá niêm yết.', 'lich-su-gia', '## Chọn cùng sản phẩm

Đối chiếu mã model, dung lượng, màu sắc, phụ kiện, tình trạng hàng và chính sách bảo hành. Hai trang có tên gần giống có thể bán hai cấu hình hoặc bộ sản phẩm khác nhau.

## Bảng so sánh cá nhân

Ghi lại từng shop, giá phân loại thực tế, phí vận chuyển, voucher áp dụng và tổng thanh toán. Khoản hoàn dự kiến nên ghi thành một cột riêng, không dùng để thay đổi số tiền phải trả.

## Kiểm tra lịch sử

Dùng [lịch sử giá](/lich-su-gia-shopee) nếu có mốc ghi nhận cho sản phẩm tương ứng. Không dùng lịch sử của shop A làm bằng chứng giá của shop B. Đọc đánh giá, điều kiện đổi trả và thông tin nhà bán trước khi quyết định.'],
            ['lich-su-gia-thieu-moc-du-lieu', 'Vì sao lịch sử giá Shopee có ngày thiếu dữ liệu?', 'Hiểu giới hạn của dữ liệu theo dõi và tránh suy luận sai từ khoảng trống trên biểu đồ.', 'lich-su-gia', '## Mốc ghi nhận không phải lịch sử đầy đủ

Một biểu đồ giá phản ánh các mốc dữ liệu mà nguồn theo dõi ghi nhận được. Khoảng trống có thể do chưa quan sát, dữ liệu không khả dụng hoặc cách lưu những lần giá thay đổi. Không thể khẳng định giá giữa hai mốc nếu không có thông tin bổ sung.

## Đọc mức thấp nhất

Mức thấp nhất trong khoảng quan sát chỉ là mức thấp nhất của các mốc có dữ liệu. Không mặc định đó là giá thấp nhất mọi thời điểm. Đối chiếu ngày ghi nhận, sản phẩm, shop và phiên bản.

## Khi công cụ chưa có dữ liệu

Thử [đổi link sản phẩm](/) hoặc xem danh sách [lịch sử giá](/lich-su-gia-shopee). Nếu vẫn thiếu dữ liệu, dùng giá thanh toán hiện tại và ngân sách cá nhân làm căn cứ, không tạo ra một mốc giá giả.'],
            ['lap-ngan-sach-san-sale-shopee', 'Cách lập ngân sách săn sale Shopee trước khi mua', 'Mẫu kế hoạch mua sắm dựa trên nhu cầu, tổng thanh toán và mức giá mục tiêu.', 'voucher', '## Chuẩn bị một danh sách ngắn

Với mỗi sản phẩm, ghi nhu cầu, mức giá tối đa, shop và phân loại cần mua. Đặt ngân sách tổng bao gồm vận chuyển, thay vì chỉ cộng giá hiển thị trên trang sản phẩm.

## Ví dụ quyết định

Nếu ngân sách 500.000 đồng và tổng thanh toán là 520.000 đồng, một khoản tiền hoàn dự kiến 30.000 đồng không làm số tiền cần thanh toán giảm xuống 490.000 đồng. Có thể chọn mã khác, bỏ món chưa cần hoặc đợi lần mua sau.

## Kiểm tra trước khi đặt

Tra cứu [deal](/san-deal-shopee), [voucher](/ma-giam-gia-shopee) và [lịch sử giá](/lich-su-gia-shopee). Kiểm tra ưu đãi tại Shopee và tránh mua thêm chỉ để đạt ngưỡng voucher. Ví dụ không phải lời hứa về ưu đãi hoặc tiền hoàn.'],
            ['check-gia-shopee-bang-link-rut-gon', 'Cách check giá Shopee bằng link rút gọn trên điện thoại', 'Hướng dẫn tra cứu đúng sản phẩm từ liên kết chia sẻ và kiểm tra trường hợp không giải mã được link.', 'lich-su-gia', '## Sao chép liên kết đúng cách

Mở trang của sản phẩm muốn kiểm tra, chọn chia sẻ và sao chép liên kết. Dán toàn bộ liên kết vào [công cụ check giá Shopee](/check-gia-shopee). Không cần đăng nhập chỉ để tra cứu giá.

## Kiểm tra kết quả

Đối chiếu tên sản phẩm và shop với trang đang xem. Một liên kết rút gọn có thể hết hạn hoặc dẫn đến chiến dịch thay vì một sản phẩm cụ thể. Nếu công cụ báo không tìm được sản phẩm, hãy quay lại đúng trang sản phẩm rồi sao chép liên kết mới. Không nhập mật khẩu hoặc OTP vào công cụ tra cứu.

## Khi giá không khớp

Giá ghi nhận có thể khác giá của phân loại bạn chọn hoặc giá sau voucher. Đọc ngày cập nhật và kiểm tra lại tổng thanh toán trong Shopee. Xem [lịch sử giá](/lich-su-gia-shopee) để có thêm dữ liệu trước khi mua.'],
            ['check-gia-shopee-theo-phan-loai', 'Check giá Shopee: vì sao giá khác nhau giữa các phân loại?', 'So sánh đúng màu sắc, dung lượng, kích cỡ và bộ phụ kiện để tránh mua nhầm.', 'lich-su-gia', '## Một trang có nhiều mức giá

Một trang sản phẩm có thể bán nhiều phiên bản hoặc bộ phụ kiện khác nhau. Giá hiển thị ban đầu có thể là mức thấp nhất trong nhóm. Sau khi chọn đúng phiên bản, giá bạn cần thanh toán có thể cao hơn.

## Ví dụ đối chiếu

Giả sử một trang bán tai nghe riêng với giá 150.000 đồng và bộ tai nghe kèm phụ kiện với giá 220.000 đồng. Mốc giá 150.000 đồng không chứng minh bộ đầy đủ đã từng được bán ở mức đó. Đây chỉ là ví dụ minh họa.

## Trước khi mua

Dán link vào [công cụ tra cứu giá](/check-gia-shopee), sau đó đối chiếu phân loại và tổng giá thanh toán. Chỉ so sánh với [lịch sử giá](/lich-su-gia-shopee) khi hiểu giới hạn của dữ liệu. Không suy ra mức giảm cho một phiên bản từ biểu đồ chung nếu nguồn không phân biệt phiên bản.'],
            ['check-hoan-tien-shopee-khong-co-du-lieu', 'Check hoàn tiền Shopee báo chưa có dữ liệu thì làm gì?', 'Phân biệt thiếu dữ liệu ước tính với một sản phẩm không đủ điều kiện nhận hoàn tiền.', 'hoan-tien', '## Không có ước tính không đồng nghĩa bằng 0

Khi nguồn dữ liệu không có thông tin giá hoặc hoa hồng phù hợp, hệ thống không thể đưa ra số tiền dự kiến đáng tin cậy. Điều đó chưa đủ để kết luận đơn hàng chắc chắn được hoàn hay không được hoàn.

## Các bước kiểm tra

Mở đúng sản phẩm, sao chép link mới và thử [check hoàn tiền Shopee](/check-hoan-tien-shopee). Nếu công cụ cảnh báo dữ liệu cũ hoặc chưa đủ dữ liệu, không dùng con số đó để lập ngân sách. Kiểm tra điều kiện chương trình tại [chính sách hoàn tiền](/chinh-sach-hoan-tien).

## Nếu vẫn muốn mua

Kiểm tra giá và voucher trong Shopee. Đăng nhập nền tảng trước khi tạo link mua hàng, nếu muốn gắn đơn đủ điều kiện với ví. Chỉ khoản hoàn đã được xác nhận và khả dụng mới có thể dùng để tính chi phí ròng.'],
            ['so-sanh-gia-sau-voucher-va-hoan-tien-shopee', 'Cách so sánh giá Shopee sau voucher và tiền hoàn dự kiến', 'Mẫu so sánh hai giỏ hàng bằng tổng thanh toán thực tế và chi phí ròng có điều kiện.', 'voucher', '## Tách hai phép tính

Tổng thanh toán gồm tiền hàng cộng phí vận chuyển và các khoản phí thực tế, trừ mức giảm được Shopee áp dụng. Chi phí ròng sau hoàn tiền chỉ được xác định khi khoản hoàn đủ điều kiện được xác nhận.

## Ví dụ so sánh

Giỏ A thanh toán 280.000 đồng, dự kiến hoàn 10.000 đồng. Giỏ B thanh toán 270.000 đồng, dự kiến hoàn 5.000 đồng. Nếu cả hai khoản hoàn đều được xác nhận, chi phí ròng lần lượt là 270.000 và 265.000 đồng. Nếu không có khoản hoàn, giá phải trả vẫn là 280.000 và 270.000 đồng. Đây là ví dụ, không phải ưu đãi đang có.

## Thực hành

Dùng [check giá](/check-gia-shopee), [kho voucher](/ma-giam-gia-shopee) và [check hoàn tiền](/check-hoan-tien-shopee) để thu thập dữ kiện. So sánh cùng sản phẩm, cùng phân loại và chỉ quyết định dựa trên khoản tiền bạn thực sự có thể thanh toán.'],
        ];
    }
}
