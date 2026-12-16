<?php declare(strict_types = 1);

namespace PHPStan\Command\ErrorFormatter;

use Nette\Utils\Json;
use PHPStan\Analyser\Error;
use PHPStan\Command\AnalysisResult;
use PHPStan\Command\Output;
use PHPStan\File\SimpleRelativePathHelper;
use PHPStan\Testing\ErrorFormatterTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use function sprintf;

class GitlabErrorFormatterTest extends ErrorFormatterTestCase
{

	public static function dataFormatterOutputProvider(): iterable
	{
		yield [
			'No errors',
			0,
			0,
			0,
			'[]',
		];

		yield [
			'One file error',
			1,
			1,
			0,
			'[
    {
        "description": "Foo",
        "check_name": null,
        "fingerprint": "6abb362772fbdccae8a28d587f4d3c7c9b53ea12f6bc6b65413d1ebd93623384",
        "severity": "major",
        "location": {
            "path": "with space/and unicode 😃/project/folder with unicode 😃/file name with \"spaces\" and unicode 😃.php",
            "lines": {
                "begin": 4
            }
        }
    }
]',
		];

		yield [
			'One generic error',
			1,
			0,
			1,
			'[
    {
        "description": "first generic error",
        "fingerprint": "53ed216d77c9a9b21d9535322457ca7d7b037d6596d76484b3481f161adfd96f",
        "severity": "major",
        "location": {
            "path": "",
            "lines": {
                "begin": 0
            }
        }
    }
]',
		];

		yield [
			'Multiple file errors',
			1,
			4,
			0,
			'[
    {
        "description": "Bar\nBar2",
        "check_name": null,
        "fingerprint": "fe79523fc7bada98c02a5b39713913e9d4bca28c19349ad9e2dfd508c10b0645",
        "severity": "major",
        "location": {
            "path": "with space/and unicode 😃/project/folder with unicode 😃/file name with \"spaces\" and unicode 😃.php",
            "lines": {
                "begin": 2
            }
        }
    },
    {
        "description": "Foo",
        "check_name": null,
        "fingerprint": "6abb362772fbdccae8a28d587f4d3c7c9b53ea12f6bc6b65413d1ebd93623384",
        "severity": "major",
        "location": {
            "path": "with space/and unicode 😃/project/folder with unicode 😃/file name with \"spaces\" and unicode 😃.php",
            "lines": {
                "begin": 4
            }
        }
    },
    {
        "description": "Foo<Bar>",
        "check_name": null,
        "fingerprint": "b385cc901ed0e76668bf301db18930722f72f1749633f3f813cd5f07a53635f4",
        "severity": "major",
        "location": {
            "path": "with space/and unicode \ud83d\ude03/project/foo.php",
            "lines": {
                "begin": 1
            }
        }
    },
    {
        "description": "Bar\nBar2",
        "check_name": null,
        "fingerprint": "1e0d1bff056902ce5c69133c81e65f6de9b632746a2e7935d8af39cd3be89daa",
        "severity": "major",
        "location": {
            "path": "with space/and unicode \ud83d\ude03/project/foo.php",
            "lines": {
                "begin": 5
            }
        }
    }
]',
		];

		yield [
			'Multiple file errors, including error with line=null',
			1,
			5,
			0,
			'[
    {
        "description": "Bar\nBar2",
        "check_name": null,
        "fingerprint": "fe79523fc7bada98c02a5b39713913e9d4bca28c19349ad9e2dfd508c10b0645",
        "severity": "major",
        "location": {
            "path": "with space/and unicode 😃/project/folder with unicode 😃/file name with \"spaces\" and unicode 😃.php",
            "lines": {
                "begin": 2
            }
        }
    },
    {
        "description": "Foo",
        "check_name": null,
        "fingerprint": "6abb362772fbdccae8a28d587f4d3c7c9b53ea12f6bc6b65413d1ebd93623384",
        "severity": "major",
        "location": {
            "path": "with space/and unicode 😃/project/folder with unicode 😃/file name with \"spaces\" and unicode 😃.php",
            "lines": {
                "begin": 4
            }
        }
    },
    {
        "description": "Bar\nBar2",
        "check_name": null,
        "fingerprint": "6d9900c4c12f8049751e3dc350bbc9627e3509b906909005f010a9c6d965cc49",
        "severity": "major",
        "location": {
            "path": "with space/and unicode \ud83d\ude03/project/foo.php",
            "lines": {
                "begin": 0
            }
        }
    },
    {
        "description": "Foo<Bar>",
        "check_name": null,
        "fingerprint": "b385cc901ed0e76668bf301db18930722f72f1749633f3f813cd5f07a53635f4",
        "severity": "major",
        "location": {
            "path": "with space/and unicode \ud83d\ude03/project/foo.php",
            "lines": {
                "begin": 1
            }
        }
    },
    {
        "description": "Bar\nBar2",
        "check_name": null,
        "fingerprint": "1e0d1bff056902ce5c69133c81e65f6de9b632746a2e7935d8af39cd3be89daa",
        "severity": "major",
        "location": {
            "path": "with space/and unicode \ud83d\ude03/project/foo.php",
            "lines": {
                "begin": 5
            }
        }
    }
]',
		];

		yield [
			'Multiple generic errors',
			1,
			0,
			2,
			'[
    {
        "description": "first generic error",
        "fingerprint": "53ed216d77c9a9b21d9535322457ca7d7b037d6596d76484b3481f161adfd96f",
        "severity": "major",
        "location": {
            "path": "",
            "lines": {
                "begin": 0
            }
        }
    },
    {
        "description": "second generic<error>",
        "fingerprint": "adc18b2c27b0ecad40aed7975b165cbe357f0cbba58582af91c0a2e7fa5d77ab",
        "severity": "major",
        "location": {
            "path": "",
            "lines": {
                "begin": 0
            }
        }
    }
]',
		];

		yield [
			'Multiple file, multiple generic errors',
			1,
			4,
			2,
			'[
    {
        "description": "Bar\nBar2",
        "check_name": null,
        "fingerprint": "fe79523fc7bada98c02a5b39713913e9d4bca28c19349ad9e2dfd508c10b0645",
        "severity": "major",
        "location": {
            "path": "with space/and unicode \ud83d\ude03/project/folder with unicode \ud83d\ude03/file name with \"spaces\" and unicode \ud83d\ude03.php",
            "lines": {
                "begin": 2
            }
        }
    },
    {
        "description": "Foo",
        "check_name": null,
        "fingerprint": "6abb362772fbdccae8a28d587f4d3c7c9b53ea12f6bc6b65413d1ebd93623384",
        "severity": "major",
        "location": {
            "path": "with space/and unicode \ud83d\ude03/project/folder with unicode \ud83d\ude03/file name with \"spaces\" and unicode \ud83d\ude03.php",
            "lines": {
                "begin": 4
            }
        }
    },
    {
        "description": "Foo<Bar>",
        "check_name": null,
        "fingerprint": "b385cc901ed0e76668bf301db18930722f72f1749633f3f813cd5f07a53635f4",
        "severity": "major",
        "location": {
            "path": "with space/and unicode \ud83d\ude03/project/foo.php",
            "lines": {
                "begin": 1
            }
        }
    },
    {
        "description": "Bar\nBar2",
        "check_name": null,
        "fingerprint": "1e0d1bff056902ce5c69133c81e65f6de9b632746a2e7935d8af39cd3be89daa",
        "severity": "major",
        "location": {
            "path": "with space/and unicode \ud83d\ude03/project/foo.php",
            "lines": {
                "begin": 5
            }
        }
    },
    {
        "description": "first generic error",
        "fingerprint": "53ed216d77c9a9b21d9535322457ca7d7b037d6596d76484b3481f161adfd96f",
        "severity": "major",
        "location": {
            "path": "",
            "lines": {
                "begin": 0
            }
        }
    },
    {
        "description": "second generic<error>",
        "fingerprint": "adc18b2c27b0ecad40aed7975b165cbe357f0cbba58582af91c0a2e7fa5d77ab",
        "severity": "major",
        "location": {
            "path": "",
            "lines": {
                "begin": 0
            }
        }
    }
]',
		];

		yield [
			'File error with identifier',
			1,
			[5, 1],
			0,
			'[
    {
        "description": "Foobar\\\\Buz",
        "check_name": "foobar.buz",
        "fingerprint": "4a62156a7a40b54d77e4598c065da54311b476d2252a59ff9f7a3ce844bade92",
        "severity": "major",
        "location": {
            "path": "with space/and unicode \ud83d\ude03/project/foo.php",
            "lines": {
                "begin": 5
            }
        }
    }
]',
		];
	}

	/**
	 * @param array{int, int}|int $numFileErrors
	 */
	#[DataProvider('dataFormatterOutputProvider')]
	public function testFormatErrors(
		string $message,
		int $exitCode,
		array|int $numFileErrors,
		int $numGenericErrors,
		string $expected,
	): void
	{
		$formatter = new GitlabErrorFormatter(new SimpleRelativePathHelper('/data/folder'));

		$this->assertSame($exitCode, $formatter->formatErrors(
			$this->getAnalysisResult($numFileErrors, $numGenericErrors),
			$this->getOutput(),
		), sprintf('%s: response code do not match', $message));

		$this->assertJsonStringEqualsJsonString($expected, $this->getOutputContent(), sprintf('%s: output do not match', $message));
	}

	public function testFingerprintDoesNotDependOnBaseDirectory(): void
	{
		$fingerprints = [];
		foreach (['/builds/runner/0/group/project', '/builds/runner/1/group/project'] as $baseDirectory) {
			$output = $this->createMock(Output::class);
			$output->expects($this->once())
				->method('writeRaw')
				->willReturnCallback(static function (string $json) use (&$fingerprints): void {
					$fingerprints[] = Json::decode($json, Json::FORCE_ARRAY)[0]['fingerprint'];
				});

			$formatter = new GitlabErrorFormatter(new SimpleRelativePathHelper($baseDirectory));
			$formatter->formatErrors(
				new AnalysisResult(
					[new Error('Foo', $baseDirectory . '/src/foo.php', 4)],
					[],
					[],
					[],
					[],
					false,
					null,
					true,
					0,
					false,
					[],
				),
				$output,
			);
		}

		$this->assertCount(2, $fingerprints);
		$this->assertSame($fingerprints[0], $fingerprints[1]);
	}

}
