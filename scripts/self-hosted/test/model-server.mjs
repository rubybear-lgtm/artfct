// Stands in for an OpenAI-compatible embeddings server and a TEI reranker, so
// the stack is testable without a model. Words that mean the same share a
// dimension, so a query can match text it has no word in common with.
import { createServer } from 'node:http';

const DIMENSIONS = 1024;
const SYNONYMS = [
    ['revenue', 'income', 'earnings', 'sales'],
    ['outage', 'downtime', 'incident'],
];

function dimension(word) {
    const group = SYNONYMS.findIndex((words) => words.includes(word));

    if (group >= 0) {
        return group;
    }

    let hash = 7;

    for (const char of word) {
        hash = (hash * 31 + char.charCodeAt(0)) % 1000;
    }

    return SYNONYMS.length + hash;
}

function embed(text) {
    const vector = Array(DIMENSIONS).fill(0);
    vector[DIMENSIONS - 1] = 0.01;

    for (const word of text.toLowerCase().match(/[a-z]{4,}/g) ?? []) {
        vector[dimension(word)] += 1;
    }

    const length = Math.hypot(...vector);

    return vector.map((value) => value / length);
}

function rerank({ query, texts }) {
    const target = embed(query);

    return texts
        .map((text, index) => {
            const similarity = embed(text).reduce(
                (sum, value, at) => sum + value * target[at],
                0,
            );

            return { index, score: Math.min(1, 2 * similarity) };
        })
        .sort((a, b) => b.score - a.score);
}

createServer((request, response) => {
    let body = '';
    request.on('data', (chunk) => (body += chunk));
    request.on('end', () => {
        const payload = JSON.parse(body || '{}');
        response.setHeader('content-type', 'application/json');
        response.end(
            JSON.stringify(
                request.url === '/rerank'
                    ? rerank(payload)
                    : {
                          data: payload.input.map((text, index) => ({
                              index,
                              embedding: embed(
                                  text.replace(/^Instruct:.*\nQuery:/s, ''),
                              ),
                          })),
                      },
            ),
        );
    });
}).listen(Number(process.argv[2]));
