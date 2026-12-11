<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\UsersModel;
use App\Utilities\JwtToken;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Exception;

class UsersController
{
    public function create_user(Request $request, Response $response)
    {
        // todo: update to only allow admins to create accounts
        // future feature: might want to add user roles and permissions too

        $form_data = $request->getParsedBody();

        // I need to write everything I need out and set it to null if it doesn't exist
        // to prevent the preg_match from going off

        $first_name = $form_data['first_name'] ?? "";
        $last_name = $form_data['last_name'] ?? "";
        $username = $form_data['username'] ?? "";
        $email = $form_data['email'] ?? "";
        $password = $form_data['password'] ?? "";

        if (
            !preg_match('/^[a-zA-Z0-9_]{3,20}$/', $first_name)
            || !preg_match('/^[a-zA-Z0-9_]{3,20}$/', $last_name)
        ) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => "Username should have between 2-50 characters and contain only letters, spaces, hyphens or apostrophes."
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{2,19}$/', $username)) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => "Invalid username, it should be at least 2 characters with no spaces"
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(400);
        }

        if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[@$!%*?&])[A-Za-z\d@$!%*?&]{8,}$/', $password)) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => "Password should be at least 8 characters and, have an uppercase, lowercase, number, and special character"
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(400);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => "Email is invalid e.g. example@gmail.com"
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(400);
        }

        try {
            // write a username checker, and email checker
            $username_check = $this->check_username($username);

            if ($username_check == true) {
                throw new Exception("Username is unavailable");
            }

            $email_check = $this->check_email($email);

            if ($email_check == true) {
                throw new Exception("Email not available");
            }

            UsersModel::create([
                'username' => $username,
                'email' => $email,
                'password' => password_hash($password, PASSWORD_DEFAULT),
                'must_change_password' => true
            ]);

            $emailSent = (new EmailController())->sendUserCredentials(
                $email,
                $first_name,
                $username,
                $password
            );

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => 'User account created successfully',
                'credentials_email_sent' => $emailSent
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(200);
        } catch (Exception $e) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => $e->getMessage()
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(400);
        }
    }

    public function login_user(Request $request, Response $response)
    {
        $form_data = $request->getParsedBody();

        $username = $form_data['username'] ?? "";
        $password = $form_data['password'] ?? "";

        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{2,19}$/', $username)) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => "Invalid username, it should be at least 2 characters with no spaces"
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(400);
        }

        if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[@$!%*?&])[A-Za-z\d@$!%*?&]{8,}$/', $password)) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => "Password should be at least 8 characters and, have an uppercase, lowercase, number, and special character"
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(400);
        }

        $user = UsersModel::where('username', '=', $username)->first();

        if ($user === null || !password_verify($password, $user->password)) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => "Invalid username or password"
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(401);
        }

        $response->getBody()->write(json_encode([
            "success" => true,
            "message" => "Log in successful",
            "access_token" => JwtToken::issueForUsername($user->username),
            "token_type" => "Bearer",
            "expires_in" => JwtToken::LIFETIME_SECONDS,
            "must_change_password" => (bool) $user->must_change_password
        ]));
        return $response->withHeader("Content-Type", "application/json")->withStatus(200);
    }

    public function get_current_user(Request $request, Response $response)
    {
        $user = $request->getAttribute('user');

        if (!$user instanceof UsersModel) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => "Unauthorized"
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(401);
        }

        $response->getBody()->write(json_encode([
            "success" => true,
            "user" => [
                "id" => $user->id,
                "username" => $user->username,
                "email" => $user->email,
                "must_change_password" => (bool) $user->must_change_password,
            ]
        ]));
        return $response->withHeader("Content-Type", "application/json")->withStatus(200);
    }

    public function update_password(Request $request, Response $response)
    {
        $user = $request->getAttribute('user');
        if (!$user instanceof UsersModel) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => "Unauthorized"
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(401);
        }

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $currentPassword = (string) ($body['current_password'] ?? '');
        $newPassword = (string) ($body['new_password'] ?? '');
        $confirmPassword = (string) ($body['confirm_password'] ?? '');

        if (!password_verify($currentPassword, $user->password)) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => "The current password is incorrect."
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(400);
        }

        if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[@$!%*?&])[A-Za-z\d@$!%*?&]{8,}$/', $newPassword)) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => "Password should be at least 8 characters and have an uppercase, lowercase, number, and special character."
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(400);
        }

        if (!hash_equals($newPassword, $confirmPassword)) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => "New password and confirmation do not match."
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(400);
        }

        if (password_verify($newPassword, $user->password)) {
            $response->getBody()->write(json_encode([
                "errors" => true,
                "message" => "New password must be different from the current password."
            ]));
            return $response->withHeader("Content-Type", "application/json")->withStatus(400);
        }

        $user->password = password_hash($newPassword, PASSWORD_DEFAULT);
        $user->must_change_password = false;
        $user->save();

        $response->getBody()->write(json_encode([
            "success" => true,
            "message" => "Password changed successfully.",
            "must_change_password" => false,
            "access_token" => JwtToken::issueForUsername($user->username),
            "token_type" => "Bearer",
            "expires_in" => JwtToken::LIFETIME_SECONDS
        ]));
        return $response->withHeader("Content-Type", "application/json")->withStatus(200);
    }

    private function check_username(string $username)
    {
        // check the database for the username
        try {
            $user_data = UsersModel::select('username')->where('username', '=', $username)->first();

            if ($user_data == null) {
                return false;
            }

            return true;
        } catch (Exception $e) {
            return $e->getMessage();
        }
    }

    private function check_email(string $email)
    {
        try {
            $user_data = UsersModel::select('email')->where('email', '=', $email)->first();

            if ($user_data == null) {
                return false;
            }

            return true;
        } catch (Exception $e) {
            return $e->getMessage();
        }
    }
}