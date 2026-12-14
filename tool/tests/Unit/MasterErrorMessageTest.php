<?php

namespace Tests\Unit;

use App\Services\MasterErrorMessage;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class MasterErrorMessageTest extends TestCase
{
    #[Test]
    public function query_exceptionはsqlとバインド値を含めず中のpdo_exceptionの文言を返す(): void
    {
        $e = new QueryException('mysql', 'INSERT INTO t (a) VALUES (?)', ['secret-value'], new PDOException('Duplicate entry'));

        $message = MasterErrorMessage::safeMessage($e);

        $this->assertSame('Duplicate entry', $message);
        $this->assertStringNotContainsString('secret-value', $message);
    }

    #[Test]
    public function query_exceptionは元の例外の文言を返す(): void
    {
        $e = new QueryException('mysql', 'SELECT 1', ['x'], new RuntimeException('inner'));
        $this->assertSame('inner', MasterErrorMessage::safeMessage($e));
    }

    #[Test]
    public function query_exception以外はmessageをそのまま返す(): void
    {
        $this->assertSame('失敗した', MasterErrorMessage::safeMessage(new RuntimeException('失敗した')));
    }

    #[Test]
    public function 長い文言は500文字で切り詰める(): void
    {
        $long = str_repeat('あ', 600);

        $this->assertSame(str_repeat('あ', 500), MasterErrorMessage::safeMessage(new RuntimeException($long)));

        $pdo = new PDOException($long);
        $this->assertSame(str_repeat('あ', 500), MasterErrorMessage::safeMessage(new QueryException('mysql', 'SELECT 1', [], $pdo)));
    }
}
