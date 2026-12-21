Feature: Write a rule
  In order to have the hub do things for me when something happens
  As the owner
  I want to write rules, and be told at once what is wrong with one

  Rules:
    - A rule has a name (1 to 100 characters) and a document: a trigger and 1 to 50 steps.
    - A new rule is on, and notifies the owner of a failed run unless told not to.
    - The document is checked against the catalog: the tool a step calls must be offered, with
      every required input and no unknown one; a destructive tool only with allowDestructive; a
      userError code either accepted or retried, not both; an
      event type must be one a service publishes; a reference must point to the trigger, the run
      or a step before it. Every problem is reported, each at its place, and nothing is kept.
    - A rule may set `maxRunsPerHour`, a whole number from 1 to 1000 (default 20).
    - A changed rule keeps being on or off as it was.

  Background:
    Given the services publish "activities.activity.*, wornways.video.rendered"
    And the services offer "activities_get" with the inputs "id: ID!"
    And the services offer the writing tool "wornways_render" with the inputs "preset: String, activityIds: [ID!]"
    And the services offer the destructive tool "wornways_delete_video" with the inputs "id: ID!"

  Scenario: A rule is kept, on
    When the owner writes the rule "Read new activities":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - id: activity
          call: activities_get
          inputs: { id: "{{ trigger.data.id }}" }
      """
    Then the rule is kept, on, notifying failures

  Scenario: Everything wrong with a rule is reported at its place
    When the owner writes the rule "Broken":
      """
      trigger: { event: bills.bill.imported }
      steps:
        - call: activities_list
        - call: activities_get
          inputs: { name: x }
        - call: wornways_delete_video
          inputs: { id: "{{ steps.later.id }}" }
        - id: later
          delay: 3 weeks
      """
    Then the rule is refused:
      | path                                 | message                                                               |
      | document.trigger.event               | No service publishes bills.bill.imported.                             |
      | document.steps.0.call                | No service offers the tool activities_list.                           |
      | document.steps.1.inputs.name         | activities_get has no input name.                                     |
      | document.steps.1.inputs              | activities_get needs the input id (ID!).                              |
      | document.steps.2                     | The reference {{ steps.later.id }} refers to a step that does not come before this one. |
      | document.steps.2.allowDestructive    | wornways_delete_video is destructive: the step runs it only with allowDestructive: true. |
      | document.steps.3.delay               | delay is a duration up to 7d (30s, 15m, 2h, 2d).                      |
    And no rule is kept

  Scenario: A userError code is either accepted or retried
    When the owner writes the rule "Undecided":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - call: wornways_render
          inputs: { preset: highlight }
          acceptErrors: [NOT_FOUND, NOT_IN_LIBRARY]
          retryErrors: [NOT_IN_LIBRARY]
        - call: wornways_render
          inputs: { preset: highlight }
          retryErrors: NOT_IN_LIBRARY
      """
    Then the rule is refused:
      | path                         | message                                                                   |
      | document.steps.0.retryErrors | A userError code is either accepted or retried, not both: NOT_IN_LIBRARY. |
      | document.steps.1.retryErrors | retryErrors is a list of userError codes (NOT_IN_LIBRARY).                |
    And no rule is kept

  Scenario Outline: A rule's hourly limit is a whole number from 1 to 1000
    When the owner writes the rule "Limited":
      """
      maxRunsPerHour: <value>
      trigger: { event: activities.activity.imported }
      steps:
        - delay: 1m
      """
    Then the rule is refused:
      | path           | message                                         |
      | document.maxRunsPerHour | maxRunsPerHour is a whole number from 1 to 1000. |
    And no rule is kept

    Examples:
      | value |
      | 0     |
      | 1001  |
      | many  |
      | 2.5   |

  Scenario: A rule needs a name, a trigger and steps
    When the owner writes the rule "  ":
      """
      trigger: { every: day }
      steps: []
      """
    Then the rule is refused:
      | path             | message                                                 |
      | name             | A name is 1 to 100 characters.                          |
      | document.trigger | The trigger is one of event, schedule or manual.        |
      | document.steps   | A rule has a list of 1 to 50 steps.                     |

  Scenario: A rule has at most 50 steps
    When the owner writes a rule of 51 steps
    Then the rule is refused:
      | path           | message                       |
      | document.steps | A rule has at most 50 steps.  |

  Scenario: Step ids are unique
    When the owner writes the rule "Twice":
      """
      trigger: { manual: { inputs: [id] } }
      steps:
        - { id: one, delay: 1m }
        - { id: one, delay: 1m }
      """
    Then the rule is refused:
      | path                 | message                                                                            |
      | document.steps.1.id  | A step id is letters, digits and _, starting with a letter, and unique in the rule. |

  Scenario: A manual rule's references name its inputs
    When the owner writes the rule "By hand":
      """
      trigger: { manual: { inputs: [activityId] } }
      steps:
        - call: activities_get
          inputs: { id: "{{ trigger.inputs.videoId }}" }
      """
    Then the rule is refused:
      | path             | message                                                                                        |
      | document.steps.0 | The reference {{ trigger.inputs.videoId }} names an input the manual trigger does not list. |

  Scenario: Conditions and schedules are checked
    When the owner writes the rule "Mornings":
      """
      trigger: { schedule: { every: day, at: "25:00" } }
      steps:
        - check:
            - { value: 1, between: 2 }
            - { value: "{{ trigger.time }}", within: soon }
      """
    Then the rule is refused:
      | path                         | message                                                                                                                       |
      | document.trigger.schedule    | Choose an absolute at, a five-field cron or an interval every (1m to 366d).                                                      |
      | document.steps.0.check.0     | A condition is { value: <value>, <operator>: <operand> } with one operator of: equals, notEquals, in, notIn, exists, hasAny, hasPhrase, lacksPhrase, contains, matches, greaterThan, lessThan, within, olderThan. |
      | document.steps.0.check.1.within | within takes a duration (48h, 2d).                                                                                         |

  Scenario: A changed rule stays off
    Given the owner has the rule "Read new activities":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - call: activities_get
          inputs: { id: "{{ trigger.data.id }}" }
      """
    And the rule "Read new activities" is off
    When the owner changes the rule "Read new activities" to "Read activities":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - { call: activities_get, inputs: { id: "{{ trigger.subject }}" } }
      """
    Then the rule is kept, off

  Scenario: A one-time alert needs a text pattern and comes last
    When the owner writes the rule "Invalid alert":
      """
      trigger: { manual: {} }
      steps:
        - check: { value: title, matches: 123 }
        - notify: { title: Early, once: true }
        - notify: { title: Bad flag, once: "yes" }
      """
    Then the rule is refused:
      | path                             | message                           |
      | document.steps.0.check.0.matches | matches takes a text pattern.     |
      | document.steps.1.notify.once     | A one-time alert must be last.     |
      | document.steps.2.notify.once     | once takes true or false.         |

  Scenario: A key is exactly one reference and a keyed rule cannot switch itself off
    When the owner writes the rule "Bad keys":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - notify: { title: Invalid, oncePer: "literal" }
        - notify: { title: Invalid, oncePer: "{{ trigger.data.id }}", once: true }
      """
    Then the rule is refused:
      | path                            | message                                           |
      | document.steps.0.notify.oncePer | Use one reference for oncePer and omit once.      |
      | document.steps.1.notify.oncePer | Use one reference for oncePer and omit once.      |

  Scenario: Invalid literals and incompatible typed references are reported together
    When the owner writes the rule "Invalid arguments":
      """
      version: 3
      trigger: { manual: { inputs: { ready: Boolean } } }
      steps:
        - call: activities_get
          inputs: { id: "{{ trigger.inputs.ready }}" }
        - call: wornways_render
          inputs: { activityIds: [null] }
        - notify: { title: Done, link: "//example.com" }
      """
    Then the rule is refused:
      | path                                 | message                                             |
      | document.version                     | Use version 2.                                      |
      | document.steps.0.inputs.id           | Expected ID!.                                       |
      | document.steps.1.inputs.activityIds  | Expected [ID!].                                     |
      | document.steps.2.notify.link         | link is a path in the admin app, starting with /.   |
