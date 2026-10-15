export default class NoSkippedPlaywrightReporter {
  skipped = [];

  onTestEnd(test, result) {
    if (result.status === 'skipped') {
      this.skipped.push(test.titlePath().join(' > '));
    }
  }

  onEnd() {
    if (this.skipped.length === 0) {
      return undefined;
    }

    process.stderr.write(
      [
        'Release E2E forbids skipped tests:',
        ...this.skipped.map(title => `- ${title}`),
        '',
      ].join('\n'),
    );

    return { status: 'failed' };
  }
}
