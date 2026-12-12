# Security Hardening + Withdrawal Email OTP Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans. Native chosen by goal (single session, sequential financial flow).

**Goal:** 0 Critical/High open, mandatory verified-email OTP bound to withdrawal transaction, admin/financial/fraud/telegram/privacy/DevSecOps verified, CI green, deploy prod verified.

**Architecture:** Existing: admin guard + AdminSessionSecurity + CloudflareAdminAccess + passkey (agent khác, không đụng), Wallet preview Crypt confirmation (5p, amount/fee/balance/bank/minimum) + ProfileSecurity bank reauth + idempotency unique(user,key) + ledger lockForUpdate. Thêm: `withdrawal_otp_challenges` table + `WithdrawalOtpService` (HMAC, atomic consume) + `POST /wallet/withdraw/otp` gửi OTP + `storeWithdrawal` bắt buộc `otp` đúng challenge binding (user, session id hash, idempotency key, amount, fee, net, bank code+number+name hashed context, email+verified_at version). Consume OTP atomically trong cùng DB transaction với `WalletService::createWithdrawal` (lock challenge row). Fail-closed nếu mail không gửi được. UI: modal bước 2 thêm ô OTP `autocomplete=one-time-code`, countdown resend 60s, masked email.

**Tech Stack:** Laravel 13.46, Filament 5.12.5, PHP 8.5, MariaDB 11.8 (prod) / SQLite (CI), PHPUnit 12.5, Vite.

**Spec:** `/goal` paste 2026-12-13 (sections 3-17). HEAD thực tế `8fbab0b` branch `fix/admin-passkey-optional`; main protection contexts quality+mariadb+security.

## Global Constraints
- Auth bổ sung tự nguyện; passkey không đụng; Cloudflare config giữ nguyên; không phí dịch vụ mới.
- OTP rút tiền: 6 số CSPRNG, 5 phút, resend ≥60s, max 5 sai/challenge, single-use, resend vô hiệu mã cũ, HMAC keyed (key từ APP_KEY-derived, không plaintext DB/log/response), gửi duy nhất tới email đã verified hiện tại (kể cả Google-verified), không đổi email qua request, mail fail = fail-closed, không fallback code.
- Binding: user_id, session, challenge id, idempotency key, amount, fee, net, bank, payout-info version (bank_changed_at timestamp + fingerprint), email + email_verified_at, expiry. Đổi bất kỳ field = challenge invalid.
- Atomic: consume+create withdrawal+ledger một transaction, lockForUpdate, idempotent replay (đã có withdrawal theo key) trả kết quả cũ cho đúng owner, không trừ tiền lần 2. Replay OTP sau consume: nếu withdrawal đã tồn tại theo key thì trả existing (idempotency thắng), OTP khác/challenge khác không tạo mới.
- Không lưu OTP/password/secret vào log/audit. Audit admin: dùng ledger `created_by+note` hiện có; bổ sung audit chỉ nếu thiếu ở sensitive ops.
- Không đổi công thức hoa hồng/phí/hạn mức. Telegram không tạo withdrawal (đã đúng: chỉ đọc điều kiện).
- CI: không weaken check. Merge chỉ khi quality+mariadb+security pass trên exact SHA.

## Review Focus
- Session fixation/replay: đổi session sau preview/request OTP → OTP cũ invalid (session binding).
- Race: 2 request cùng OTP+key đồng thời → đúng 1 withdrawal, 1 lần hold.
- Google/Telegram-only user chưa verify email thật: OTP email phải bị chặn tới khi email_verified_at có giá trị (hướng dẫn verify), dù `AuthPolicy::verificationRequired` hiện return false khi có google/telegram — OTP path chặt hơn eligibility.
- Mail transport `log/array` ở prod = fail-closed chặn rút (dùng ProfileSecurity::mailAvailable pattern), test dùng Mail::fake vẫn pass.
- Resend spam: throttle route + cooldown DB 60s + max attempts tổng + invalid cũ.

---
### Task 1: Audit xác nhận Critical/High (admin, wallet, telegram, backup, headers)
**Files:** read-only: `app/Providers/Filament/AdminPanelProvider.php`, `app/Http/Middleware/AdminSessionSecurity.php`, `app/Services/CloudflareAdminAccess.php`, `.github/scripts/backup-*.sh,deploy-termux.sh`, `app/Services/TelegramBotService.php`, Shopee import services.
- [ ] 2 security-reviewer agents báo cáo → phân loại, chỉ fix Critical/High có file:line.
- [ ] Verify: `rg is_admin|available_balance` fillable reachable từ non-admin request? Filament policy? prod headers (đã thấy CSP/HSTS/cookies secure qua curl).

### Task 2: Migration + model + factory withdrawal_otp_challenges
**Files:** Create `database/migrations/*_create_withdrawal_otp_challenges_table.php`, `app/Models/WithdrawalOtpChallenge.php`, `database/factories/WithdrawalOtpChallengeFactory.php`
**Interfaces:** columns: id uuid pk? dùng string uuid, user_id FK cascade, session_hash char64, idempotency_key uuid, amount_vnd, fee_vnd, net_amount_vnd, bank_code, payout_hash char64 (HMAC bank context), email_hash char64, email_verified_at datetime, otp_hash char64, attempts unsigned, consumed_at nullable, expires_at, created_at; index(user_id,created_at), unique(idempotency_key?) — key unique per user qua withdrawals đã có; challenge theo key: unique(user_id,idempotency_key) để resend thay thế cùng challenge.
- [ ] Test migration chạy trên SQLite+MariaDB CI.

### Task 3: WithdrawalOtpService (TDD unit/feature)
**Files:** Create `app/Services/WithdrawalOtpService.php`, `app/Mail/WithdrawalOtpMail.php`, `resources/views/emails/withdrawal-otp.blade.php`
**Interfaces:** `issue(User $user, array $confirmation, Request $request): WithdrawalOtpChallenge` — re-validate eligibility/bank/reauth như preview, kiểm email verified thật (`email && email_verified_at`), mailAvailable (trừ testing fake), cooldown 60s theo user+key, tạo OTP `random_int(100000,999999)` formatted 6, HMAC-SHA256 với key=`hash_hmac('sha256','withdrawal-otp', APP_KEY)` trên `challengeId|user|sessionHash|key|amount|fee|net|payoutHash|emailHash|otp`; resend: attempts reset? Spec: giới hạn tổng khi resend — giữ cột `total_attempts` cộng dồn qua resend cùng key, max 5 sai tổng? Áp: sai ≥5 → challenge dead. `verifyAndConsume(...): void` lockForUpdate, check consumed/expired/attempts/mismatch → increment attempts khi sai, hash_equals. `maskEmail()`.
- [ ] RED tests: đúng, sai, hết hạn, used, khác user/session, đổi amount/bank/email, resend vô hiệu cũ, spam cooldown, unverified email, mail fail fail-closed, không plaintext trong DB.

### Task 4: HTTP flow (TDD feature)
**Files:** Modify `WalletController.php` (preview giữ nguyên; thêm `requestOtp()` + `storeWithdrawal` nhận `otp`), `routes/web.php` (`POST /wallet/withdraw/otp` throttle 5,1 + service cooldown), `WalletService::createWithdrawal` thêm optional param `?WithdrawalOtpChallenge $otpChallenge` → trong transaction: nếu confirmation!=null (HTTP path) bắt buộc challenge hợp lệ và consume (set consumed_at) trước hold; existing idempotency return sớm trước consume-check sau first success (replay cùng key trả cũ). Service gọi trực tiếp không confirmation (tests nội bộ/admin fixture) giữ nguyên — HTTP layer là trust boundary.
- [ ] RED: không OTP → 422/409 không tạo lệnh; OTP đúng → tạo 1; replay OTP → không double; concurrent 2 request → 1.
- [ ] Cập nhật `tests/Feature/WalletHistoryTest.php` helper confirm() gửi OTP lấy từ Mail fake (capture mailable) hoặc challenge plaintext capture qua Mail fake assert + đọc OTP từ mailable property.

### Task 5: UI modal OTP
**Files:** Modify `resources/views/wallet/index.blade.php`, `resources/js/app.js` (wallet submit section ~2836+): sau preview hiện ô OTP + nút gửi/gửi lại (countdown 60s từ response `resend_after`), masked email, paste/autofill, error giữ nguyên số tiền đã nhập, nút Xác nhận rút disabled tới khi đủ 6 số.
- [ ] Browser test hiện có pass; build Vite.

### Task 6: Findings còn lại Critical/High từ Task 1 (nếu có) + backup verify
- [ ] Fix tối thiểu + regression test mỗi finding. Backup scripts: đọc, xác minh encrypted/off-site/checksum bằng workflow backup hiện có (chạy tay workflow_dispatch khi cần, không restore prod).
- [ ] `composer audit`, `npm audit`, gitleaks/semgrep = CI security job.

### Task 7: Full verify → PR → CI → merge main → deploy → prod smoke
- [ ] Local: phpunit target + pint. CI exact SHA 3 jobs pass. PR từ branch hiện tại? Tạo branch `feat/withdrawal-email-otp` từ HEAD hiện tại (giữ passkey branch nguyên), push, PR vào main, merge sau checks pass, theo dõi deploy + smoke-test.sh + curl headers/OTP route 401/302.
- [ ] Báo cáo scorecard theo bằng chứng, PASS/FAIL trung thực, remaining risks.
