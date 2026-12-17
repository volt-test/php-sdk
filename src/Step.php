<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\InvalidJsonPathException;
use VoltTest\Exceptions\InvalidRegexException;
use VoltTest\Exceptions\InvalidRequestValidationException;
use VoltTest\Exceptions\InvalidStepException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Extractors\CookieExtractor;
use VoltTest\Extractors\Extractor;
use VoltTest\Extractors\HeaderExtractor;
use VoltTest\Extractors\HtmlExtractor;
use VoltTest\Extractors\JsonExtractor;
use VoltTest\Extractors\RegexExtractor;
use VoltTest\Validators\StatusValidator;
use VoltTest\Validators\Validator;

class Step
{
    private string $name;

    private Request $request;

    private array $extracts = [];

    /** @var list<StatusValidator> */
    private array $validations = [];

    private string $thinkTime = ''; // Default think time which is the think time after the step is executed

    public function __construct(string $name)
    {
        if (empty($name)) {
            throw new InvalidStepException('Step name cannot be empty');
        }
        $this->name = $name;
        $this->request = new Request();
    }

    /**
     * @throws InvalidRequestValidationException
     */
    public function get(string $url): self
    {
        $this->request->setMethod('GET')->setUrl($url);

        return $this;
    }

    /**
     * @throws InvalidRequestValidationException
     */
    public function post(string $url, string $body = ''): self
    {
        $this->request->setMethod('POST')->setUrl($url)->setBody($body);

        return $this;
    }

    /**
     * @throws InvalidRequestValidationException
     */
    public function delete(string $url): self
    {
        $this->request->setMethod('DELETE')->setUrl($url);

        return $this;
    }

    /**
     * @throws InvalidRequestValidationException
     */
    public function patch(string $url, string $body = ''): self
    {
        $this->request->setMethod('PATCH')->setUrl($url)->setBody($body);

        return $this;
    }

    /**
     * @throws InvalidRequestValidationException
     */
    public function put(string $url, string $body = ''): self
    {
        $this->request->setMethod('PUT')->setUrl($url)->setBody($body);

        return $this;
    }

    /**
     * @throws InvalidRequestValidationException
     */
    public function head(string $url): self
    {
        $this->request->setMethod('HEAD')->setUrl($url);

        return $this;
    }

    /**
     * @throws InvalidRequestValidationException
     */
    public function options(string $url): self
    {
        $this->request->setMethod('OPTIONS')->setUrl($url);

        return $this;
    }

    /**
     * @throws InvalidRequestValidationException
     */
    public function header(string $name, string $value): self
    {
        $this->request->addHeader($name, $value);

        return $this;
    }

    public function extractFromCookie(string $variableName, string $selector): self
    {
        $cookieExtractor = new CookieExtractor($variableName, $selector);
        if (! $cookieExtractor->validate()) {
            throw new VoltTestException(
                sprintf(
                    'Invalid regex pattern provided: "%s". Step: "%s". Variable: "%s".',
                    $selector,
                    $this->name,
                    $variableName
                )
            );
        }
        $this->extracts[] = $cookieExtractor;

        return $this;
    }

    /*
     * Extracts a value from the response header
     * @param string $variableName The name of the variable to store the extracted value
     * @param string $selector The regex pattern to use to extract the value
     * @return self
     * @throws VoltTestException
     * */
    public function extractFromHeader(string $variableName, string $selector): self
    {
        $headerExtractor = new HeaderExtractor($variableName, $selector);
        if (! $headerExtractor->validate()) {
            throw new VoltTestException(
                sprintf(
                    'Invalid regex pattern provided: "%s". Step: "%s". Variable: "%s".',
                    $selector,
                    $this->name,
                    $variableName
                )
            );
        }
        $this->extracts[] = $headerExtractor;

        return $this;
    }

    /**
     * Extracts a value from the response json body
     * @param string $variableName The name of the variable to store the extracted value
     * @param string $jsonPath The json path to use to extract the value
     * @return self
     * @throws InvalidJsonPathException
     */
    public function extractFromJson(string $variableName, string $jsonPath): self
    {
        $jsonExtractor = new JsonExtractor($variableName, $jsonPath);
        $jsonExtractor->validate();
        $this->extracts[] = $jsonExtractor;

        return $this;
    }

    /**
     * Extracts a value using a regex pattern
     * @param string $variableName The name of the variable to store the extracted value
     * @param string $selector The regex pattern to use to extract the value
     * @return self
     * @throws InvalidRegexException
     */
    public function extractFromRegex(string $variableName, string $selector): self
    {
        $regexExtractor = new RegexExtractor($variableName, $selector);
        if (! $regexExtractor->validate()) {
            throw new InvalidRegexException('Invalid regex selector or variable name');
        }
        $this->extracts[] = $regexExtractor;

        return $this;
    }

    public function extractFromHtml(string $variableName, string $selector, ?string $attribute = null): self
    {
        $htmlExtractor = new HtmlExtractor($variableName, $selector, $attribute);
        $this->extracts[] = $htmlExtractor;

        return $this;
    }

    /**
     * Checks that the response status is $expected. A failed status check fails the run.
     *
     * Example: $step->validateStatus('ok', 200)
     *
     * @param string $name the check's label in the results; blank means "status in [<code>]"
     *
     * @throws ConfigException when $expected is not from 100 to 599, or the step already has a
     *                         status check with the same label
     */
    public function validateStatus(string $name, int $expected): self
    {
        if ($expected < 100 || $expected > 599) {
            throw new ConfigException(sprintf(
                'validateStatus() takes an HTTP status code from 100 to 599, got %d (step "%s")',
                $expected,
                $this->name
            ));
        }

        $validator = new StatusValidator($name, $expected);
        foreach ($this->validations as $existing) {
            if ($existing->label() === $validator->label()) {
                throw new ConfigException(sprintf(
                    'Step "%s" already has a status check labelled "%s"; give each validateStatus() in a step its own name',
                    $this->name,
                    $validator->label()
                ));
            }
        }
        $this->validations[] = $validator;

        return $this;
    }

    public function setThinkTime(string $thinkTime): self
    {
        if (! preg_match('/^\d+[smh]$/', $thinkTime)) {
            throw new VoltTestException('Invalid think time format. Use <number>[s|m|h]');
        }
        $this->thinkTime = $thinkTime;

        return $this;
    }

    public function toArray(): array
    {
        $array = [
            'name' => $this->name,
            'request' => $this->request->toArray(),
        ];
        if ($this->extracts !== []) {
            $array['extract'] = array_map(static fn (Extractor $extract): array => $extract->toArray(), $this->extracts);
        }
        if ($this->validations !== []) {
            $array['checks'] = array_map(static fn (Validator $check): array => $check->toArray(), $this->validations);
        }
        if (trim($this->thinkTime) !== '') {
            $array['think_time'] = $this->thinkTime;
        }

        return $array;
    }
}
