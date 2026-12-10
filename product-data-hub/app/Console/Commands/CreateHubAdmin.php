<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class CreateHubAdmin extends Command
{
    protected $signature = 'hub:admin';

    protected $description = 'Tạo tài khoản đăng nhập Shopee Product Data Hub';

    public function handle(): int
    {
        $name = $this->ask('Tên');
        $email = $this->ask('Email');
        $password = $this->secret('Mật khẩu (ít nhất 12 ký tự)');
        $validation = Validator::make(compact('name', 'email', 'password'), [
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users',
            'password' => 'required|string|min:12',
        ]);

        if ($validation->fails() || strlen((string) $password) > 72) {
            $this->error($validation->errors()->first() ?: 'Mật khẩu dài tối đa 72 byte.');

            return self::FAILURE;
        }

        User::create($validation->validated());
        $this->info('Đã tạo tài khoản quản trị.');

        return self::SUCCESS;
    }
}
