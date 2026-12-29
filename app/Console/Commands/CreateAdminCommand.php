<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\OutputInterface;

class CreateAdminCommand extends Command
{
    protected $signature = 'admin:create
        {email? : Email đăng nhập của quản trị viên}
        {--name= : Tên hiển thị}
        {--password= : Mật khẩu ban đầu (hoặc biến môi trường ADMIN_INITIAL_PASSWORD); bỏ trống để sinh ngẫu nhiên}';

    protected $description = 'Tạo tài khoản quản trị viên với mật khẩu ngẫu nhiên hoặc do người vận hành cung cấp';

    public function handle(): int
    {
        $email = trim((string) ($this->argument('email') ?? ''));
        if ($email === '' && $this->input->isInteractive()) {
            $email = trim((string) $this->ask('Email quản trị viên'));
        }

        $email = mb_strtolower($email);
        $validator = Validator::make(['email' => $email], [
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
        ]);
        if ($validator->fails()) {
            $this->error('Email quản trị không hợp lệ.');

            return self::FAILURE;
        }

        if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            $this->error('Email này đã tồn tại. Không ghi đè tài khoản hiện có.');

            return self::FAILURE;
        }

        $name = trim((string) ($this->option('name') ?? ''));
        if ($name === '') {
            $name = strstr($email, '@', true) ?: $email;
        }

        $suppliedPassword = $this->option('password');
        if (! is_string($suppliedPassword) || $suppliedPassword === '') {
            $envPassword = env('ADMIN_INITIAL_PASSWORD');
            $suppliedPassword = is_string($envPassword) ? $envPassword : '';
        }

        $generatedPassword = $suppliedPassword === '';
        if ($generatedPassword) {
            $password = $this->generateTemporaryPassword();
        } else {
            $password = $suppliedPassword;
            if (mb_strlen($password) < 12) {
                $this->error('Mật khẩu quản trị phải có ít nhất 12 ký tự.');

                return self::FAILURE;
            }
        }

        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'is_admin' => true,
            'email_verified_at' => now(),
        ])->save();

        $this->info("Đã tạo quản trị viên {$user->email} (ID {$user->getKey()}).");
        if ($generatedPassword) {
            $this->output->writeln('Mật khẩu tạm thời (chỉ hiển thị một lần): '.$password, OutputInterface::OUTPUT_RAW);
            $this->warn('Hãy lưu mật khẩu vào trình quản lý mật khẩu, đăng nhập /admin và đăng ký passkey trước khi đăng xuất.');
        } else {
            $this->line('Mật khẩu được lấy từ tham số/bí mật môi trường và không được hiển thị.');
        }

        return self::SUCCESS;
    }

    protected function generateTemporaryPassword(): string
    {
        return Str::password(24);
    }
}
