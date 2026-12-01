/// Metadata describing an active serverless Web Function (JavaScript or PHP) on Zenbase.
class ZenbaseFunctionSummary {
  /// Function slug name used when invoking it.
  final String name;

  /// Execution runtime (`'js'` for Node.js worker_threads or `'php'` for PHP 8.5).
  final String runtime;

  /// Optional human-readable description.
  final String? description;

  /// Whether the function is currently active.
  final bool isActive;

  /// ISO-8601 creation timestamp.
  final String? createdAt;

  /// ISO-8601 last update timestamp.
  final String? updatedAt;

  /// Creates a [ZenbaseFunctionSummary].
  const ZenbaseFunctionSummary({
    required this.name,
    this.runtime = 'php',
    this.description,
    required this.isActive,
    this.createdAt,
    this.updatedAt,
  });

  /// Whether this function runs on the JavaScript (Node.js worker_threads) runtime.
  bool get isJavaScript => runtime == 'js';

  /// Parses a [ZenbaseFunctionSummary] from JSON.
  factory ZenbaseFunctionSummary.fromJson(Map<String, dynamic> json) {
    final rawRuntime = (json['runtime'] ?? '').toString().trim();

    return ZenbaseFunctionSummary(
      name: (json['name'] ?? '').toString(),
      runtime: rawRuntime.isNotEmpty ? rawRuntime : 'php',
      description: json['description'] as String?,
      isActive: json['is_active'] == true || json['is_active'] == 1,
      createdAt: json['created_at'] as String?,
      updatedAt: json['updated_at'] as String?,
    );
  }
}
