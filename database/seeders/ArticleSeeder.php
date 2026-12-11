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
        $drafts = [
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
        ];

        foreach ($drafts as [$slug, $title, $summary, $category, $body]) {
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
}
