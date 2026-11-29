/// Metadata describing an active serverless PHP Web Function on Zenbase.
class ZenbaseFunctionSummary {
  /// Function slug name used when invoking it.
  final String name;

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
    this.description,
    required this.isActive,
    this.createdAt,
    this.updatedAt,
  });

  /// Parses a [ZenbaseFunctionSummary] from JSON.
  factory ZenbaseFunctionSummary.fromJson(Map<String, dynamic> json) {
    return ZenbaseFunctionSummary(
      name: (json['name'] ?? '').toString(),
      description: json['description'] as String?,
      isActive: json['is_active'] == true || json['is_active'] == 1,
      createdAt: json['created_at'] as String?,
      updatedAt: json['updated_at'] as String?,
    );
  }
}
