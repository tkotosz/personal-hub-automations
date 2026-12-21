Feature: Limits that keep rules safe
  In order not to have a rule run away
  As the owner
  I want a rule that starts too often to pause itself, and a run to end after 7 days

  Rules:
    - A rule runs at most 20 times within an hour. Past that it turns itself off (paused, with the
      reason) and the owner is notified once; the runs it started go on.
    - A rule may name its own limit instead (rule_limit.feature).
    - A run counts once it passes its rule's first check, or from its start when the rule has no
      check. A run a check stops at once (an event the rule is not about) never counts, so a rule
      that filters is not turned off by a burst of other events; a rule that loops still is.
    - A run that has not ended after 7 days is stopped as timed out, and notifies the owner.

  Background:
    Given the services publish "activities.activity.*"
    And the owner has the rule "Echo":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - delay: 7d
        - delay: 1d
      """

  Scenario: A rule that starts too often pauses itself
    When 21 activities are imported within an hour
    Then the rule "Echo" ran 20 times
    And the rule "Echo" is paused
    And the owner is notified "Automation paused": "Echo ran 20 times within an hour, so it was turned off. Turn it on again once it is fixed."

  Scenario: Runs a check stops at once do not count
    Given the owner has the rule "Only a1":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - check: [{ value: "{{ trigger.data.id }}", equals: a1 }]
        - delay: 1d
      """
    When 30 activities are imported within an hour
    Then the rule "Only a1" ran 30 times
    And the rule "Only a1" is on, not paused

  Scenario: Runs past the first check count
    Given the owner has the rule "Checked echo":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - check: [{ value: "{{ trigger.data.id }}", exists: true }]
        - delay: 1d
      """
    When 21 activities are imported within an hour
    Then the rule "Checked echo" is paused

  Scenario: A run ends after 7 days
    Given the event "activities.activity.imported" arrived with:
      """
      id: a1
      """
    When 7 days pass
    Then the run is "timed out"
    And the run ended: "Stopped after 7 days."
    And the owner is notified "Automation failed"
