# Changelog

### 0.22.22 (2026-12-26)

- add: `PHPParameter::$hasDefaultValue` and `PHPParameter::$defaultValueSource`, the default value as it is written in the source. `$defaultValue` is `null` for a required parameter, for `= null` and for a value that is unknown, such as an undefined constant
- add: `$earlierDeclarations` has the other declarations if something is declared more than once, for example in an `if` / `else` or in several stub files. Before, all but the last one were lost
- add: `getMethodsWithInherited()` returns the methods of a class, interface, trait or enum including the ones of its traits, parent classes and interfaces. Until now, they were only known with reflection
- add: an entry of `$traitAdaptations` has `isFinal` if it makes a method final (`method as final`, PHP 8.3)
- add: `$tagsByName` has the text of all tags. In `$tagNames`, repeated tags replace each other

### 0.22.21 (2026-12-26)

- fix (behavior change): the files of a directory are parsed in the order of their paths instead of the order the filesystem returns them in. If several files declare the same name, the last declaration wins, so the result could differ between two machines
- fix: a method that is declared more than once in the same class, interface, trait or enum, such as in stubs for different PHP versions, is the last declaration instead of a mix of all of them (return type of the first one, parameters of every one). The promoted properties of a class come from the last constructor, too

### 0.22.20 (2026-12-25)

- fix: `summary`, `description` and the tags (`hasDeprecatedTag`, `tagNames`, ...) of methods that are only read through reflection, such as those of a trait or a parent class in another file, are no longer empty. `getMethodsInfo()` therefore returns their `fullDescription`, `is_deprecated`, `is_internal` etc., and leaves out the deprecated ones with `$skipDeprecatedMethods`
- fix: constants have the tags of their docblock. php-parser attaches it to the `const` or `define()` statement, where it was never looked for
- fix: `*` no longer appears in the description of a tag if double-quoted text goes over more than one line, for example in `typeFromPhpDocMaybeWithComment`

### 0.22.19 (2026-12-23)

- fix (behavior change): constants that refer to something else no longer have the name of their target as value. `const A = Foo::BAR`, `const B = Suit::Hearts->value` or `define('C', foo())` returned `'BAR'`, `'value'` and `'foo'`; now the value is resolved, or `null` if it is unknown. `::class` resolves to the class name with a leading backslash, like in property and parameter defaults. With reflection enrichment the real values are read, including enum cases, for which referenced classes are loaded like for property and parameter defaults; `ParserOptions::astOnly()` still loads no code, so references to other constants are `null` there
- fix (behavior change): the `type` of a constant without a type declaration is `null` instead of `'string'` or `'null'` if its value is unknown; `'null'` now always means that the value is `null`
- fix (behavior change): array values have the keys PHP gives them. `[...self::LIST]` is unpacked instead of nested, `true`, `1.9` and `null` as keys become `1`, `1` and `''`, and an array with a key or an unpacked array that cannot be resolved is `null` (its type is still `array`) instead of getting made-up keys
- fix (behavior change): constants from `define()` have the name that was passed to it, because PHP ignores the namespace of the call. `define('FOO', 1)` in the namespace `N` is `FOO` instead of `\N\FOO`, and no longer replaces the constant of a `const FOO` in that namespace
- fix (behavior change): syntax errors in `getParseErrors()` start with the file and line of the source, such as `src/Foo.php:12 | Syntax error, unexpected ';' on line 12`, or `?:12` for source code without a file, instead of a path and line inside of php-parser. That path is also gone from the exceptions of `getAstFromString()`, `getAstFromFile()` and the `getFileInfo*()` methods
- fix: valid constants with dynamic names, such as `self::{'BAR'}` or `(new A)->{'b'}`, no longer abort the parse
- fix: a declaration whose model cannot be read, such as a class with the invalid attribute `#[Attr(...)]`, is reported by `getParseErrors()` with its file and line instead of aborting the parse of all files; nested namespaces no longer abort it either
- fix: elements of an array value that cannot be resolved are `null` instead of an internal placeholder string
- fix: private and protected constants referenced through `self::` in property and parameter defaults are resolved if the class is loaded
- fix: a reference such as `self::X` no longer loads the class it is in if that class uses syntax newer than the running PHP
- fix: `parent::class` in property and parameter defaults is `null` instead of `'\parent'`, and `SELF::X` and `Foo::CLASS` are recognized in any case
- fix: an autoloader that throws while a referenced constant is resolved leaves the value unknown instead of aborting the parse

### 0.22.18 (2026-12-22)

- perf: function and method bodies that cannot contribute to the models are left out before php-parser builds the AST. This needs php-parser 5 and a source the running PHP accepts; bodies with `define()`, nested functions, classes or an error only php-parser reports are kept, and any error leads to a complete parse, so models, positions and parse errors stay the same. `getAstFromString()` / `getAstFromFile()` still return all bodies
- perf: names are resolved in a single direct walk over the AST instead of a `NodeTraverser` run with two visitors
- perf: PHPDoc tags are memoized one by one (new internal `MemoizingTagFactory`), because different docblocks often contain the same tag; needs reflection-docblock 6
- perf: the documented types of all parameters are read from a docblock once instead of once per parameter

### 0.22.17 (2026-12-22)

- perf: model extraction no longer builds cyclic ASTs: it links only the parents the models read and releases them afterwards, so ASTs are freed by reference counting instead of repeated garbage collector runs; `getAstFromString()` / `getAstFromFile()` still link every node
- perf: reuse one php-parser instance, reuse docblock tokens and parsed PHPDoc types, and stop serializing the whole container to key each anonymous class (the opaque keys of anonymous classes change and are now stable between runs)
- fix (behavior change): syntax errors php-parser recovers from are now reported by `getParseErrors()`; before, a partially parsed file looked error-free. Its models are still returned, so callers that treat every parse error as fatal may now stop on such files
- fix: constants, `define()`, enum cases and default values no longer expose raw php-parser nodes or lose data: constant expressions such as `-1`, `1 << 3` or `'a' . 'b'` are evaluated, array keys are kept, `true`, `false` and known constants resolve to their value instead of their name, and unresolvable values are `null`
- fix: `ParserOptions::astOnly()` no longer autoloads classes referenced from property defaults, class constants or enum cases, and no longer reads constants the running application defined
- fix: `@property-read` / `@property-write` tags are no longer dropped next to `@property` tags
- fix: `throws` lists every `@throws` tag once when reflection enrichment is enabled
- fix: constants of anonymous classes are attached to their class
- fix: `define()` calls without a static name and value, and class constant fetches on expressions, no longer abort the parse; `define` is matched case-insensitively
- fix: parsing `/lib` no longer includes models from a sibling directory such as `/lib2`
- fix: parallel parsing resolves and orders duplicate names and parse errors like a sequential run

### 0.22.16 (2026-12-18)

- fix: the Composer dist archive no longer ships `benchmarks/`, `tools/` and `.php-cs-fixer.dist.php`

### 0.22.15 (2026-10-09)

- Add `AstDeclarationFinder`: `classLikeFqn()`, `classLikes()` (by fully qualified name) and `methods()` (by name and optional exact line span) over the AST from `PhpCodeParser::getAstFromString()`. Consumers that map evidence to exactly one declaration get all candidates and decide what zero or several matches mean.

### 0.22.14 (2026-10-09)

- Add `ImportContext` (`fromSource()` / `fromAst()`): the namespace and class imports of a file, with `resolveClassName()` resolving a written class name like PHP does (absolute, import, alias, group use, namespace). Lets consumers check whether two files resolve the same spelling to the same class.
- Add `UnusedImports::find()`: class imports that nothing in the file refers to any more (comments and docblocks count as use; grouped, `function` and `const` imports are not judged).

### 0.22.13 (2026-10-08)

- memoize docblock parsing behind `DocFactoryProvider` (new `MemoizingDocBlockFactory`, bounded to 2048 entries): the models asked for the same docblock text many times per file (172 `create()` calls for 18 unique docblocks in a 25 KB file), and that was the largest single cost of model extraction; the cache is keyed on docblock text plus namespace context, so results are unchanged
- return independent docblocks from the memoizing factory so removing a tag cannot affect a subsequent parse
- stop caching file contents in `getPhpFiles()` / `getFromFile()` / `getFromDirectory()`: the persistent cache was keyed on `filemtime()` (one-second resolution), so two edits within the same second could return stale source, and a cache hit cost more than re-reading the file; directory parsing now always reads the current file contents
- extract models from a single tree walk: the new internal `AstPreparationVisitor` merges parent linking and PHPDoc context attachment and records the nodes `ASTVisitor` reacts to, so the second full AST traversal is replaced by replaying those nodes (about 10% faster on `agent-map/src`, identical output)
- `voku/simple-cache` is no longer used by the parser; the requirement is left in `composer.json` for now so installs do not change

### 0.22.12 (2026-10-05)

- add `AstNodeInspector::ownedRange()` so consumers that walk the raw php-parser AST get the owned declaration range (the node plus the PHPDoc comment in front of it, including one in front of attributes) without reconstructing it; it returns `null` for nodes without source positions
- share that implementation with the model fields `sourceStartLine`, `sourceEndLine`, `sourceStartFilePos` and `sourceEndFilePos` added in 0.22.11; model behavior is unchanged

### 0.22.11 (2026-10-05)

- add the owned source range to every parsed model as nullable `sourceStartLine`, `sourceEndLine`, `sourceStartFilePos` and `sourceEndFilePos`: the declaration plus the PHPDoc comment in front of it (php-parser keeps the PHPDoc outside the node range; PHP attributes are already inside it); `line`, `endLine`, `startFilePos`, `endFilePos` and `pos` keep their node-range meaning
- keep the owned range `null` where a model does not exclusively own a declaration: reflection-backed models, items of a multi-item `const` or property statement, and `define()` calls; a single-item class constant, file-level `const` or property statement owns its whole statement
- document the node range versus the owned range in the README and cover both with `OwnedSourceRangeTest`, so consumers that edit or delete declarations no longer have to reconstruct the range from the AST

### 0.22.10 (2026-10-04)

- fix `PhpCodeParser::getFromString()` so it always treats its argument as raw PHP source, even when that string happens to equal an existing file or directory path; keep `getPhpFiles()` unchanged as the backwards-compatible mixed path-or-source entry point
- share source/file model finalisation internally so the explicit source fix preserves project-autoloader handling, `ParserOptions`, inheritance/interface finalisation and path-scoped filtering without duplicating parser behavior
- add regression coverage for the existing-path collision that exposed the ambiguity downstream in `voku/agent-map`

### 0.22.9 (2026-10-03)

- add explicit `ParserOptions::astOnlyParallel()` for sufficiently large CLI directory parses; it uses bounded `pcntl` workers only for AST-only parsing and falls back to the existing sequential path when parallel execution is unavailable or not worthwhile
- preserve cross-file interface / inheritance / `{@inheritdoc}` semantics by parallelizing parse + name resolution + file-local model extraction only, then performing cross-file finalisation once in the parent process
- replace the ineffective CPU-sized sequential chunk with measured parallel work: the GitHub Actions proof found the selected boundary semantically identical and about 1.2x-1.45x faster for 16-27 real parser source files on a 4-core runner
- add fail-fast `PhpCodeParser::getFromFile()` and `getFromDirectory()` entry points so new callers can make file/directory intent explicit; keep `getPhpFiles()` unchanged as the backwards-compatible mixed path-or-source entry point
- stop suppressing cache-write warnings: a cache backend returning `false` remains non-fatal, while real serializer/adapter warnings and exceptions stay visible instead of being hidden by `@`
- add a locked production-only CI proof for the declared `nikic/php-parser 4.18.0` dependency floor and keep that fixture outside Renovate updates
- simplify and harden CI coverage reporting: Coveralls now aggregates only the PHP 8.1/8.5 runtime edges across parser v4/v5, preserving the full correctness matrix while cutting the post-merge workflow wall time substantially
- bind manual release tagging to an exact validated `master` SHA, require a successful push CI run, re-check `master` immediately before tagging, pin the write-authorized checkout action, and guard those fail-closed release invariants with a regression test

### 0.22.8 (2026-10-01)

- fix: stop parsing from recursing without bound when a class or interface extends itself, directly or through a partner (`class Foo extends Foo`, `interface I1 extends I2` / `interface I2 extends I1`); `combineImplementedInterfaces()` and `combineParentInterfaces()` now track the types they already expanded and finish with what the source declares
- fix: `Utils::findParentClassDeclaringConstant()` never advanced up the `extends` chain, so resolving `self::CONSTANT` for a class that does not declare the constant itself looped forever; it now walks to the declaring parent, stops at an unknown parent or a cycle, and falls back to the requested class as before
- add regression coverage for cyclic and acyclic inheritance in `CyclicInheritanceTest`

### 0.22.7 (2026-09-30)

- fix: keep `ParserOptions::astOnly()` source-bound by preserving process-global constants as `PHPAttributeExpression` instead of resolving them from the running PHP process
- preserve native PHP array-key coercion for boolean, float and null attribute array keys, while falling back to the full expression for unresolved keys
- fail closed to the full attribute array expression when an implicit append would overflow `PHP_INT_MAX`
- clarify the public attribute-argument contract and add regression coverage for unresolved operators, nested expressions, scalar array keys, overflow and unresolved array keys

### 0.22.6 (2026-09-30)

- fix: preserve the full enclosing PHP attribute expression when an unresolved operand appears inside boolean negation, ternary and other constant-expression operators instead of coercing the unresolved value through PHP object truthiness
- keep structured attribute arrays usable by evaluating their values recursively while retaining unresolved nested expressions as `PHPAttributeExpression`
- add regression coverage for unresolved composite operands and context-free nested constant expressions

### 0.22.5 (2026-09-30)

- fix: preserve unresolved PHP attribute expressions as `PHPAttributeExpression` so consumers can distinguish expressions from real string literals
- preserve structured attribute argument arrays and statically known `::class` references
- keep `ParserOptions::astOnly()` free of application-class autoloading while retaining reflection-enriched backwards compatibility
- add regression coverage for class constants, dynamic class-constant expressions and structured attribute arguments

### 0.22.4 (2026-09-16)

- add `ParserOptions` and an optional `$options` argument on `PhpCodeParser::getPhpFiles()` / `getFromString()`. `ParserOptions::astOnly()` parses strictly what the source declares: the analysed code is never autoloaded, no class-like is reflected, no parent hierarchy is pulled into the container, and an unresolvable class-constant default stays unresolved instead of compiling its declaring class into the parsing process
- the default stays `ParserOptions::default()`, i.e. today's reflection-enriched behaviour, so existing callers are unaffected
- for a per-file symbol index the difference is large: parsing a PHPUnit test class with `astOnly()` yields only that class instead of the class plus `PHPUnit\Framework\TestCase` and `PHPUnit\Framework\Assert`, which in one measured repository cut structural extraction of 339 files from 275s to 15s and the cached payload from 47.5 MB to 1.1 MB

### 0.22.3 (2026-08-16)

- add `AstNodeInspector` helpers for exact node source slices, one-based start columns, and shallow value-independent AST shape fingerprints so downstream analyzers can reuse parser mechanics without reimplementing traversal plumbing
- fix PHP 8.5 relative `self` / `parent` / `static` type preservation so lexical AST types win only when AST evidence exists, while pure Reflection stays honest
- fix inheritdoc merging when no parent class exists by avoiding null parent lookups

### 0.22.2 (2026-08-05)

- BREAKING (output only): `PHPProperty::$type` / `PHPParameter::$type` read via reflection are now consistently fully qualified, e.g. `Psr\Container\ContainerInterface` is now reported as `\Psr\Container\ContainerInterface`. Previously the leading `\` was only added when `class_exists()` happened to be true, so interfaces, enums-in-unloadable-files and any not-yet-autoloadable class silently lost it, while the AST path always emitted it. Both paths now agree. Consumers that compare these strings verbatim have to expect the leading `\` (built-in types, `self`, `parent`, `static` and intersection types are unchanged)
- BREAKING (output only): enum cases no longer show up in `PHPEnum::$constants`; they were already available (with more detail) via `$cases` / `$caseDetails`
- fix: formatting a reflected property/parameter type no longer autoloads the referenced class, which could fatal when that class uses syntax the current runtime cannot compile
- fix: `PHPEnum` read from a plain `ReflectionClass` (which is what `Utils::createClassReflectionInstance()` returns) now reports `$scalarType` and `$cases` / `$caseDetails`; before, that data was only filled in when a `ReflectionEnum` was passed explicitly
- fix: `PHPEnum::$is_final` / `$is_abstract` / `$is_anonymous` now always reflect the language guarantees (`true` / `false` / `false`) instead of staying `null` when the enum could not be autoloaded
- fix: traits with constants use the shared PHP-version autoload guard again, so the runtime-compatibility check is identical for classes, interfaces, traits and enums
- add regression coverage for all of the above, plus a public-API surface test, model invariants over the whole code base and end-to-end coverage of every `PhpCodeParser` entry point

### 0.22.1 (2026-07-13)

- fix: reflecting/parsing a private or protected class constant referenced from outside its declaring class (via `constant()` / `ReflectionParameter::getDefaultValue()`) threw an uncaught `\Error` and aborted the whole parse; now recovered gracefully
- fix: `PHPConst` reflection path assigned an unnormalized `gettype()` string (e.g. `'NULL'` instead of `'null'`) when a constant's value couldn't be resolved
- add regression coverage for parsing/reflecting code that references private/protected constants across class boundaries
- fix: phpstan dead-catch false positive on the `\Error` catch around `ReflectionParameter::getDefaultValue()` (its stub only declares `\ReflectionException`, but it also throws `\Error` at runtime for this case)

### 0.22.0 (2026-07-10)

- add source-range info to every model element: `endLine`, `startFilePos`, `endFilePos` (byte offsets), enabling precise `sed`/byte-range reads of a single declaration without loading the whole file
- add `PHPFileInfo` + `PhpCodeParser::getFileInfoFromFile()` for a lightweight per-file summary (namespaces, imports, declares)
- add `PhpCodeParser::getAstFromFile()` / `getAstFromString()` to expose the names-resolved php-parser AST directly for syntax outside the compact Model API
- add import-aware, resolved phpdoc types via `PhpDocContextConnector`: `typeFromPhpDocResolved` / `returnTypeFromPhpDocResolved` resolve aliased class names (e.g. `use Vendor\Payload as Message;`) without touching legacy rendered fields
- add `$traitUses` / `$traitAdaptations` (aliasing, `insteadof`) to class-like models; interfaces now retain all declared parent interfaces
- add `$throws` (from `@throws`), `is_returned_by_ref`, and (for methods) `is_abstract` to function/method models; add `is_promoted` to parameters
- add `PHPEnumCase` + `$caseDetails` on `PHPEnum` for source-aware, attribute-aware enum cases, alongside the existing legacy `$cases` value map
- fix: only the first property in a multi-property declaration (e.g. `public $a, $b;`) was parsed; all properties in the group are now read
- add extensive regression coverage for the above

### 0.21.0 (2026-04-21)

- BREAKING: runtime support now requires PHP >= 8.1 (instead of PHP >= 7.4), while the parser still analyzes older PHP source syntax from PHP 5.3 through PHP 8.5
- add broad PHP 8.x syntax and metadata support, including enums, attributes, typed constants, readonly / promoted properties, `#[\Override]`, and property hooks with asymmetric visibility
- improve phpdoc parsing and recovery for malformed docs, modern type syntax, inherited annotations, and raw `@param` / `@return` preservation
- modernize parser compatibility and dependencies: support `nikic/php-parser` v4.18 and v5, update phpDocumentor / phpdoc-parser / phpunit / phpstan dependencies, and replace React-based file reads
- improve autoloading and reflection safety for version-specific syntax and better file read error reporting
- add extensive regression coverage plus feature validation for analyzable PHP source syntax from PHP 5.3 through PHP 8.5

### 0.20.1 (2023-08-11)

- use "phpstan/phpdoc-parser" for more phpdocs

### 0.20.0 (2023-07-31)

- add support for "readonly" properties
- replace deprecated "parts" property from nikic/PHP-Parser
- use "phpstan/phpdoc-parser" as fallback for parameters e.g. for `callable()` types
- use php types
- add more tests


### 0.19.6 (2022-09-23)

- try to fix autoload #11
- inheritDoc: use all types (not only from phpdoc) from parent classes & interfaces
- add more tests


### 0.19.5 (2022-08-30)

- support for "::class" from PHP 8


### 0.19.4 (2022-08-30)

- fix fatal error for non existing classes


### 0.19.3 (2022-08-27)

- update "phpdocumentor/type-resolver" (with support for int-ranges)
- clean-up some errors reported by phpstan


### 0.19.2  (2022-02-15)

- quick-fix for missing namespaces in types


### 0.19.1  (2022-02-15)

- optimize NULL detecting from reflection for types
- "BasePHPClass" -> add more information from reflection
- "PHPConst" -> add "visibility"


### 0.19.0  (2022-02-02)

- use native php reflection, instead of (slower) better reflection
- remove "react/filesystem" (not working with phar files)

### 0.18.2  (2021-11-29)

- temporary fix for phpdoc like `int<0,1>`
- update dependencies

### 0.18.1  (2021-10-22)

- update dependencies

### 0.18.0 (2021-10-03)

- update dependencies

### 0.17.0 (2021-07-27)

- update dependencies

### 0.16.6 (2020-12-26)

- "PhpCodeParser" -> optimize exception handling of "amphp/parallel" for async code analysis per file

### 0.16.5 (2020-12-26)

- "PhpCodeParser" -> ignore exceptions from auto loaded external classes

### 0.16.4 (2020-11-18)

- "PhpCodeParser" -> allow different file extensions

### 0.16.3 (2020-10-31)

- fix php variable detection

### 0.16.2 (2020-10-30)

- save the raw phpdoc for "@return" and "@param" v2

### 0.16.1 (2020-10-30)

- save the raw phpdoc for "@return" and "@param"

### 0.16.0 (2020-10-30)

- support for modern phpdocs for "@param" and "@return"

### 0.15.3 (2020-10-06)

- update vendor libs
- PHP 7.2 as minimal requirement
- remove custom PseudoTypes for phpDocumentor (PseudoTypes are now build in into phpDocumentor itself)
- add more tests

### 0.15.2 (2020-09-04)

- save special phpdoc @tags and the content of these tags

### 0.15.1 (2020-09-04)

- optimize performance via static cache

### 0.15.0 (2020-08-31)

- move "PhpCodeChecker" in a separate repository
- move "PhpCodeDumpApi" in a separate repository
- clean-up vendor dependencies

### 0.14.0 (2020-08-23)

- "PhpCodeCheckerCommand" -> allow to exclude some files
- optimize parallel execution (cpu cores === max parallel executions)
- update vendor (phpdocumentor & better-reflection)

### 0.13.2 (2020-08-07)

- "PhpCodeParser" -> add "getFromClassName()"

### 0.13.1 (2020-07-21)

- "PhpCodeParser" -> fix for inheritdoc comments

### 0.13.0 (2020-07-16)

- "PHPTrait" -> add support for "Trait"-files

### 0.12.0 (2020-07-05)

- "PhpCodeParser" -> fix cache key
- "PhpCodeChecker" -> fix the autoloader parameter

### 0.11.0 (2020-06-18)

- "PHPInterface" -> fix recursion
- "PhpCodeParser" -> analyse only ".php" files in the given path

### 0.10.0 (2020-06-18)

- "PhpCodeParser" -> ignore errors outside the current file-path-scope
- "PhpCodeParser" -> use more generic autoloader logic
- "PhpCodeChecker" -> fix more inheritdoc errors

### 0.9.0 (2020-06-16) 

- "PhpCodeChecker" -> check wrong phpdocs from class properties
- "PhpCodeParser" -> allow to exclude some files

### 0.8.0 (2020-06-16)

- replace PhpReflection with BetterReflection v2
- fix bugs reported by PhpStan & PhpCodeCheck

### 0.7.0 (2020-06-02)

- replace PhpReflection with BetterReflection

### 0.6.0 (2020-05-25)

- "PhpCodeParser" -> fetch phpdoc-data for @inheritdoc

### 0.5.0 (2020-05-25)

- "ParserErrorHandler" -> show more parsing errors in the results
- "PHPInterface" -> fix PhpReflection usage

### 0.4.2 (2020-05-23)

- "PhpCodeCheckerCommand" -> fix "$skipMixedTypesAsError" usage 

### 0.4.1 (2020-05-23)

- "PHPFunction" -> fix phpdoc parsing error

### 0.4.0 (2020-05-23)

- add default values for parameter and properties
- add types from default values
- normalize types (e.g. double => float)

### 0.3.0 (2020-05-20)

- "PHPClass" fix phpdoc
- add "PhpCodeChecker"-class

### 0.2.1 (2020-05-20)

- fix code issues reported by psalm + phpstan

### 0.2.0 (2020-05-19)

- use "amphp/parallel" for async code analyse per file

### 0.1.0 (2020-05-14)

- init (forked from "JetBrains/phpstorm-stubs")
- add "PHPProperties"
- add "PHP Reflection" AND / OR "nikic/PHP-Parser"
- get phpdocs types via phpDocumentor (+ psalm)
