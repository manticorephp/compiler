<?php
// unserialize() of a cache-like object graph: many classes sharing property names, typed, private and protected slots.
final class E0
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own0 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own0 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own0 + \strlen($this->name) + \count($this->tags);
    }
}

final class E1
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own1 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own1 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own1 + \strlen($this->name) + \count($this->tags);
    }
}

final class E2
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own2 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own2 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own2 + \strlen($this->name) + \count($this->tags);
    }
}

final class E3
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own3 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own3 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own3 + \strlen($this->name) + \count($this->tags);
    }
}

final class E4
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own4 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own4 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own4 + \strlen($this->name) + \count($this->tags);
    }
}

final class E5
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own5 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own5 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own5 + \strlen($this->name) + \count($this->tags);
    }
}

final class E6
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own6 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own6 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own6 + \strlen($this->name) + \count($this->tags);
    }
}

final class E7
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own7 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own7 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own7 + \strlen($this->name) + \count($this->tags);
    }
}

final class E8
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own8 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own8 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own8 + \strlen($this->name) + \count($this->tags);
    }
}

final class E9
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own9 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own9 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own9 + \strlen($this->name) + \count($this->tags);
    }
}

final class E10
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own10 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own10 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own10 + \strlen($this->name) + \count($this->tags);
    }
}

final class E11
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own11 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own11 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own11 + \strlen($this->name) + \count($this->tags);
    }
}

final class E12
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own12 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own12 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own12 + \strlen($this->name) + \count($this->tags);
    }
}

final class E13
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own13 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own13 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own13 + \strlen($this->name) + \count($this->tags);
    }
}

final class E14
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own14 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own14 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own14 + \strlen($this->name) + \count($this->tags);
    }
}

final class E15
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own15 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own15 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own15 + \strlen($this->name) + \count($this->tags);
    }
}

final class E16
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own16 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own16 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own16 + \strlen($this->name) + \count($this->tags);
    }
}

final class E17
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own17 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own17 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own17 + \strlen($this->name) + \count($this->tags);
    }
}

final class E18
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own18 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own18 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own18 + \strlen($this->name) + \count($this->tags);
    }
}

final class E19
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own19 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own19 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own19 + \strlen($this->name) + \count($this->tags);
    }
}

final class E20
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own20 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own20 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own20 + \strlen($this->name) + \count($this->tags);
    }
}

final class E21
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own21 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own21 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own21 + \strlen($this->name) + \count($this->tags);
    }
}

final class E22
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own22 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own22 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own22 + \strlen($this->name) + \count($this->tags);
    }
}

final class E23
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own23 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own23 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own23 + \strlen($this->name) + \count($this->tags);
    }
}

final class E24
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own24 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own24 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own24 + \strlen($this->name) + \count($this->tags);
    }
}

final class E25
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own25 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own25 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own25 + \strlen($this->name) + \count($this->tags);
    }
}

final class E26
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own26 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own26 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own26 + \strlen($this->name) + \count($this->tags);
    }
}

final class E27
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own27 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own27 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own27 + \strlen($this->name) + \count($this->tags);
    }
}

final class E28
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own28 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own28 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own28 + \strlen($this->name) + \count($this->tags);
    }
}

final class E29
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own29 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own29 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own29 + \strlen($this->name) + \count($this->tags);
    }
}

final class E30
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own30 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own30 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own30 + \strlen($this->name) + \count($this->tags);
    }
}

final class E31
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own31 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own31 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own31 + \strlen($this->name) + \count($this->tags);
    }
}

final class E32
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own32 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own32 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own32 + \strlen($this->name) + \count($this->tags);
    }
}

final class E33
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own33 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own33 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own33 + \strlen($this->name) + \count($this->tags);
    }
}

final class E34
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own34 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own34 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own34 + \strlen($this->name) + \count($this->tags);
    }
}

final class E35
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own35 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own35 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own35 + \strlen($this->name) + \count($this->tags);
    }
}

final class E36
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own36 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own36 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own36 + \strlen($this->name) + \count($this->tags);
    }
}

final class E37
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own37 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own37 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own37 + \strlen($this->name) + \count($this->tags);
    }
}

final class E38
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own38 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own38 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own38 + \strlen($this->name) + \count($this->tags);
    }
}

final class E39
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own39 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own39 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own39 + \strlen($this->name) + \count($this->tags);
    }
}

final class E40
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own40 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own40 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own40 + \strlen($this->name) + \count($this->tags);
    }
}

final class E41
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own41 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own41 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own41 + \strlen($this->name) + \count($this->tags);
    }
}

final class E42
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own42 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own42 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own42 + \strlen($this->name) + \count($this->tags);
    }
}

final class E43
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own43 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own43 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own43 + \strlen($this->name) + \count($this->tags);
    }
}

final class E44
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own44 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own44 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own44 + \strlen($this->name) + \count($this->tags);
    }
}

final class E45
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own45 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own45 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own45 + \strlen($this->name) + \count($this->tags);
    }
}

final class E46
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own46 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own46 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own46 + \strlen($this->name) + \count($this->tags);
    }
}

final class E47
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own47 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own47 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own47 + \strlen($this->name) + \count($this->tags);
    }
}

final class E48
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own48 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own48 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own48 + \strlen($this->name) + \count($this->tags);
    }
}

final class E49
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own49 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own49 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own49 + \strlen($this->name) + \count($this->tags);
    }
}

final class E50
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own50 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own50 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own50 + \strlen($this->name) + \count($this->tags);
    }
}

final class E51
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own51 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own51 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own51 + \strlen($this->name) + \count($this->tags);
    }
}

final class E52
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own52 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own52 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own52 + \strlen($this->name) + \count($this->tags);
    }
}

final class E53
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own53 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own53 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own53 + \strlen($this->name) + \count($this->tags);
    }
}

final class E54
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own54 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own54 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own54 + \strlen($this->name) + \count($this->tags);
    }
}

final class E55
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own55 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own55 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own55 + \strlen($this->name) + \count($this->tags);
    }
}

final class E56
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own56 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own56 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own56 + \strlen($this->name) + \count($this->tags);
    }
}

final class E57
{
    public int $id;
    protected string $name;
    private float $score;
    public bool $active;
    protected array $tags;
    private ?string $note;
    public mixed $meta;
    public int $own57 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own57 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own57 + \strlen($this->name) + \count($this->tags);
    }
}

final class E58
{
    protected int $id;
    private string $name;
    public float $score;
    protected bool $active;
    private array $tags;
    public ?string $note;
    protected mixed $meta;
    public int $own58 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own58 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own58 + \strlen($this->name) + \count($this->tags);
    }
}

final class E59
{
    private int $id;
    public string $name;
    protected float $score;
    private bool $active;
    public array $tags;
    protected ?string $note;
    private mixed $meta;
    public int $own59 = 0;
    public ?object $next = null;

    public function fill(int $i): void
    {
        $this->id = $i;
        $this->name = "n" . $i;
        $this->score = $i / 4;
        $this->active = $i % 2 === 0;
        $this->tags = ["a", "b$i"];
        $this->note = $i % 3 ? null : "x";
        $this->meta = $i;
        $this->own59 = $i;
    }

    public function sum(): int
    {
        return $this->id + $this->own59 + \strlen($this->name) + \count($this->tags);
    }
}

$items = [];
$prev = null;
for ($i = 0; $i < 600; $i++) {
    $e = match ($i % 60) {
        0 => new E0(),
        1 => new E1(),
        2 => new E2(),
        3 => new E3(),
        4 => new E4(),
        5 => new E5(),
        6 => new E6(),
        7 => new E7(),
        8 => new E8(),
        9 => new E9(),
        10 => new E10(),
        11 => new E11(),
        12 => new E12(),
        13 => new E13(),
        14 => new E14(),
        15 => new E15(),
        16 => new E16(),
        17 => new E17(),
        18 => new E18(),
        19 => new E19(),
        20 => new E20(),
        21 => new E21(),
        22 => new E22(),
        23 => new E23(),
        24 => new E24(),
        25 => new E25(),
        26 => new E26(),
        27 => new E27(),
        28 => new E28(),
        29 => new E29(),
        30 => new E30(),
        31 => new E31(),
        32 => new E32(),
        33 => new E33(),
        34 => new E34(),
        35 => new E35(),
        36 => new E36(),
        37 => new E37(),
        38 => new E38(),
        39 => new E39(),
        40 => new E40(),
        41 => new E41(),
        42 => new E42(),
        43 => new E43(),
        44 => new E44(),
        45 => new E45(),
        46 => new E46(),
        47 => new E47(),
        48 => new E48(),
        49 => new E49(),
        50 => new E50(),
        51 => new E51(),
        52 => new E52(),
        53 => new E53(),
        54 => new E54(),
        55 => new E55(),
        56 => new E56(),
        57 => new E57(),
        58 => new E58(),
        59 => new E59(),
    };
    $e->fill($i);
    $e->next = $i % 5 ? $prev : null;
    $prev = $e;
    $items[] = $e;
}
$blob = serialize($items);
$n = 200 * $argc;
$sum = 0;
for ($r = 0; $r < $n; $r++) {
    foreach (unserialize($blob) as $e) {
        $sum += $e->sum();
    }
}
echo strlen($blob), ' ', crc32($blob), ' ', $sum, ' ', crc32(serialize(unserialize($blob))), "\n";
