<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

/** HTTP wire format spoken by a provider. */
enum Wire: string
{
    /** POST {base}/chat/completions — OpenAI, Groq, OpenRouter, DeepSeek, Mistral, Ollama /v1, LM Studio, vLLM... */
    case OpenAi = 'openai';
    /** POST {base}/messages — Anthropic Messages API. */
    case Anthropic = 'anthropic';
    /** POST {base}/models/{model}:generateContent — Google Gemini API. */
    case Gemini = 'gemini';
}
